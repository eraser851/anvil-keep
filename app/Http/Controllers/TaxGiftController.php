<?php

namespace App\Http\Controllers;

use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Models\TaxDocument;
use App\Models\TaxManualItem;
use App\Models\TaxTag;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Support\DateOnly;
use App\Taxes\FieldRefused;
use App\Taxes\ManualItemService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Gifts not in money, typed by hand (Keep 0.6, plan section D, Z13; mockup
 * charitable, "Add a gift not in money"): add, change and remove one. The
 * value is the one the person states; Keep values nothing.
 */
class TaxGiftController extends Controller
{
    use PicksTaxYear;

    public function __construct(private readonly ManualItemService $items) {}

    public function create(Request $request): View
    {
        [$year] = $this->taxYear($request);

        return view('taxes.gift-form', $this->form(null, $year));
    }

    public function store(Request $request): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->refusing(function () use ($values): RedirectResponse {
            $item = $this->items->add($values);

            return redirect()->route('taxes.charitable', ['year' => $item->tax_year])->with('status', "Added {$item->recipient}, {$item->amount()->format()}, the value you stated.");
        });
    }

    public function edit(TaxManualItem $item): View
    {
        return view('taxes.gift-form', $this->form($item, $item->tax_year));
    }

    public function update(Request $request, TaxManualItem $item): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->refusing(function () use ($item, $values): RedirectResponse {
            $this->items->update($item, $values);

            return redirect()->route('taxes.charitable', ['year' => $item->tax_year])->with('status', "Saved {$item->recipient}.");
        });
    }

    public function destroy(TaxManualItem $item): RedirectResponse
    {
        $year = $item->tax_year;
        $name = $item->recipient;
        $this->items->remove($item);

        return redirect()->route('taxes.charitable', ['year' => $year])->with('status', "Removed the gift to {$name}.")->with('status_detail', 'The history keeps it.');
    }

    /** @return array<string, mixed> */
    private function form(?TaxManualItem $item, int $year): array
    {
        $tags = ManualItemService::tags();

        if ($item !== null && ! $tags->contains('id', $item->tax_tag_id)) {
            $tags->prepend($item->tag);
        }

        $current = (int) DateOnly::today()->format('Y');
        $choices = array_values(array_unique([...range(max($year, $current) + 1, min($year, $current) - 2), $year]));
        rsort($choices);

        return [
            'item' => $item,
            'tags' => $tags,
            'years' => $choices,
            'documents' => TaxDocument::query()->kept()->orderByDesc('tax_year')->orderBy('id')->get(),
            'history' => $item === null ? [] : Describe::entries(History::of('tax_manual_item', $item->id)),
            'values' => [
                'year' => (int) old('year', $item?->tax_year ?? $year),
                'tag' => (int) old('tag', $item?->tax_tag_id ?? $tags->first()?->id),
                'date' => old('date', $item?->date->format('Y-m-d') ?? ''),
                'recipient' => old('recipient', $item?->recipient ?? ''),
                'description' => old('description', (string) $item?->description),
                'amount' => old('amount', $item?->amount()->toPlainString() ?? ''),
                'note' => old('note', (string) $item?->note),
                'document' => old('document', $item?->tax_document_id),
            ],
        ];
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function validated(Request $request): array|RedirectResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1900,2200'],
            'tag' => ['required', 'integer', ValidationRule::exists('tax_tags', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'recipient' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'amount' => ['required', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
            'document' => ['nullable', 'integer'],
        ], [
            'year.required' => 'Choose the tax year it is for.',
            'tag.required' => 'Choose its tag.',
            'tag.exists' => 'Choose its tag.',
            'date.required' => 'Enter the date it was given.',
            'date.date_format' => 'Enter the date it was given.',
            'recipient.required' => 'Enter who received it.',
            'description.required' => 'Say what was given, such as "Two bags of clothing".',
            'amount.required' => 'Enter the value you state for it.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return [
            'tax_year' => (int) $data['year'],
            'tag' => TaxTag::query()->findOrFail((int) $data['tag']),
            'date' => $data['date'],
            'recipient' => $data['recipient'],
            'description' => $data['description'],
            'amount' => $amount,
            'note' => $data['note'] ?? null,
            'document' => isset($data['document']) ? (int) $data['document'] : null,
        ];
    }

    /** @param  \Closure(): RedirectResponse  $action */
    private function refusing(\Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (FieldRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        }
    }
}

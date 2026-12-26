<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Invest\Gains;
use App\Models\Account;
use App\Models\Category;
use App\Models\Rule;
use App\Models\TaxDocument;
use App\Models\TaxTag;
use App\Models\TaxTagLink;
use App\Models\TransactionSplit;
use App\Support\DateOnly;
use App\Support\Show;
use App\Taxes\IncomeByCategory;
use App\Taxes\PackageData;
use App\Taxes\PackageMaker;
use App\Taxes\PaymentsYear;
use App\Taxes\PurposeItems;
use App\Taxes\StarterTags;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Taxes\TagTotals;
use App\Taxes\TaxYears;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Taxes (Keep 0.6, KEEP_0.6_PLAN.md sections A and J; mockups year, tags):
 * back in the navigation with six tabs: Year, Tags, Documents
 * (TaxDocumentController), Payments (TaxPaymentController), Gains
 * (TaxListsController) and Package (TaxPackageController). Every
 * page says "Keep organizes your records for tax time. It isn't tax advice,
 * and it doesn't file anything." (Z1), and every page with totals states the
 * sign rule (Z21).
 */
class TaxesController extends Controller
{
    use PicksTaxYear;
    use RefusesPlainly;

    public function __construct(
        private readonly TagService $tags,
        private readonly TagTotals $totals,
    ) {}

    /**
     * The Year tab (mockups year, year-empty, year-first): each tag's total by
     * purpose; medical (by paying account), charitable giving (money and not
     * in money), payments and withholding, gains and money in by category,
     * each total linking to the list that adds up to it; and what was moved
     * into the year or out of it (Z5); the year's documents in the vault; and
     * the package, with what changed since the last one.
     */
    public function year(Request $request, PurposeItems $purposes, PaymentsYear $payments, Gains $gains, IncomeByCategory $income, PackageData $package, PackageMaker $maker): View
    {
        [$year, $years] = $this->taxYear($request);

        $items = $this->totals->items($year);
        $byTag = $this->totals->byTag($year);

        // Counted in this year though dated in another (moved in), and dated in this year but counted in another (moved out).
        $movedIn = $items->whereNotNull('moved_from')->unique('transaction_id')->values();
        $movedOut = TaxTagLink::query()->with(['transaction', 'line.transaction', 'tag'])->whereNotNull('tax_year')->where('tax_year', '!=', $year)->get()
            ->filter(fn (TaxTagLink $l): bool => (int) DateOnly::parse(($l->transaction ?? $l->line?->transaction)->date)->format('Y') === $year)
            ->unique(fn (TaxTagLink $l): int => ($l->transaction ?? $l->line->transaction)->id)
            ->values();

        $summary = $gains->summary((string) $year);
        $byPayee = $payments->byPayee($year);
        $charitable = $purposes->charitable($year);
        $statements = $payments->fromStatements($year);
        $documents = TaxDocument::query()->kept()->where('tax_year', $year)->get();
        $packageData = $package->year($year);

        return view('taxes.year', [
            'year' => $year,
            'years' => $years,
            'byPurpose' => $byTag->filter(fn (array $row): bool => $row['count'] > 0)->groupBy(fn (array $row): string => $row['tag']->purpose->value),
            'tagNames' => TaxTag::query()->pluck('name', 'id'),
            'movedIn' => $movedIn,
            'movedOut' => $movedOut,
            'accounts' => Account::query()->pluck('name', 'id'),
            'hasTags' => TaxTag::query()->exists(),
            'firstUse' => ! $this->tags->starterOffered(),
            'starters' => array_keys(StarterTags::all()),
            'medical' => $purposes->medical($year),
            'charitable' => $charitable,
            'payments' => $byPayee,
            'statements' => $statements,
            'withholding' => $payments->withholding($year),
            'gains' => $summary,
            'income' => $income->year($year),
            'documents' => $documents,
            'withoutDocument' => count(array_filter($packageData['charitable']['rows'], static fn (array $r): bool => $r['mark'] !== null)),
            'since' => $maker->changesSince($year),
            'nothing' => $items->isEmpty() && $movedOut->isEmpty() && $documents->isEmpty() && $byPayee === [] && $statements['rows']->isEmpty()
                && $charitable['goods']->isEmpty() && $summary['counted'] === [] && $summary['basis_missing'] === [] && $summary['tax_advantaged'] === [],
        ]);
    }

    /**
     * One tag's items in a tax year (the list each total on the Year tab
     * links to): every item TagTotals counts for the tag in that year, moved
     * items included where they count, with the total at its foot, the same
     * figure as the Year tab's (Z5, Z21).
     */
    public function items(Request $request, TaxTag $tag): View
    {
        [$year, $years] = $this->taxYear($request);

        $items = $this->totals->items($year)->where('tax_tag_id', $tag->id)->values();
        $lines = TransactionSplit::query()->whereIn('transaction_id', $items->whereNotNull('line_id')->pluck('transaction_id')->unique())
            ->selectRaw('transaction_id, count(*) as n')->groupBy('transaction_id')->pluck('n', 'transaction_id');

        return view('taxes.tag-items', [
            'tag' => $tag,
            'year' => $year,
            'years' => $years,
            'items' => $items,
            'total' => TagTotals::total($items->pluck('amount_minor')->all()),
            'accounts' => Account::query()->pluck('name', 'id'),
            'categories' => Category::query()->with('group')->get()->mapWithKeys(fn (Category $c): array => [$c->id => $c->label()]),
            'rules' => Rule::query()->get(['id', 'position', 'name'])->keyBy('id'),
            'lineCounts' => $lines->map(fn (mixed $n): int => (int) $n),
        ]);
    }

    /** The Tags tab: the list in its order, the starter list offered once, and "Make your own". */
    public function index(Request $request): View
    {
        $year = TaxYears::chosen($request->query('year'), (int) DateOnly::today()->format('Y'));
        $byTag = $this->totals->byTag($year)->keyBy(fn (array $row): int => $row['tag']->id);
        $tags = $this->tags->all();
        $ruleCounts = [];

        foreach ($this->totals->items($year) as $item) {
            if ($item->rule_id !== null) {
                $ruleCounts[$item->rule_id] = ($ruleCounts[$item->rule_id] ?? 0) + 1;
            }
        }

        return view('taxes.tags', [
            'year' => $year,
            'tags' => $tags,
            'byTag' => $byTag,
            'used' => $tags->mapWithKeys(fn (TaxTag $t): array => [$t->id => $this->tags->isUsed($t)]),
            'offerStarters' => ! $this->tags->starterOffered(),
            'starters' => array_keys(array_filter(StarterTags::all(), fn (TagPurpose $p, string $name): bool => ! $tags->contains(fn (TaxTag $t): bool => mb_strtolower($t->name) === mb_strtolower($name)), ARRAY_FILTER_USE_BOTH)),
            'purposes' => TagPurpose::cases(),
            'suggesting' => Category::query()->with(['group', 'suggestedTag'])->whereNotNull('suggested_tax_tag_id')->get()->sortBy(fn (Category $c): string => $c->label())->values(),
            'rules' => Rule::query()->with('tag')->whereNotNull('tax_tag_id')->orderBy('position')->get(),
            'ruleCounts' => $ruleCounts,
            'values' => ['name' => old('name', ''), 'purpose' => old('purpose', TagPurpose::Other->value), 'note' => old('note', '')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->orBack(function () use ($data): RedirectResponse {
            $tag = $this->tags->add($data['name'], TagPurpose::from($data['purpose']), $data['note'] ?? null);

            return redirect()->route('taxes.tags')->with('status', "Added the tag {$tag->name}.")
                ->with('status_detail', 'Tag transactions on their page, from Spending\'s bulk bar, by a rule or by a category.');
        }, 'name');
    }

    /** The starter list (Z3): the names ticked, none ticked for the person. */
    public function starters(Request $request): RedirectResponse
    {
        $names = array_values(array_filter((array) $request->input('starters', []), 'is_string'));

        if ($names === []) {
            return redirect()->route('taxes.tags')->withErrors(['starters' => 'Tick the tags to add, or choose Not now.']);
        }

        $added = $this->tags->addStarters($names);

        return redirect()->route('taxes.tags')->with('status', 'Added '.Show::count($added, 'tag').'.')
            ->with('status_detail', 'You can rename or retire any of them, and make your own.');
    }

    public function notNow(): RedirectResponse
    {
        $this->tags->markStarterOffered();

        return redirect()->route('taxes.tags')->with('status', 'No tags added.')->with('status_detail', 'The list stays below whenever you want it.');
    }

    public function edit(TaxTag $tag): View
    {
        return view('taxes.tag-edit', [
            'tag' => $tag,
            'purposes' => TagPurpose::cases(),
            'used' => $this->tags->isUsed($tag),
            'values' => ['name' => old('name', $tag->name), 'purpose' => old('purpose', $tag->purpose->value), 'note' => old('note', (string) $tag->note)],
        ]);
    }

    public function update(Request $request, TaxTag $tag): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->orBack(function () use ($tag, $data): RedirectResponse {
            $this->tags->edit($tag, $data['name'], TagPurpose::from($data['purpose']), $data['note'] ?? null);

            return redirect()->route('taxes.tags')->with('status', "Saved the tag {$tag->name}.");
        }, 'name');
    }

    public function move(Request $request, TaxTag $tag): RedirectResponse
    {
        $up = $request->input('direction') === 'up';
        $this->tags->move($tag, $up ? 'up' : 'down');

        // Moved from "Change the order": back to it, saying where the tag stands now.
        $back = $request->boolean('order') ? array_filter(['year' => $request->integer('year'), 'order' => 1]) : [];

        return redirect()->route('taxes.tags', $back)->with('status', "Moved {$tag->name} ".($up ? 'up.' : 'down.'))
            ->with('status_detail', 'It is now number '.$tag->refresh()->position.' of '.TaxTag::query()->count().'.');
    }

    public function retire(TaxTag $tag): RedirectResponse
    {
        $this->tags->retire($tag);

        return redirect()->route('taxes.tags')->with('status', "Retired {$tag->name}.")
            ->with('status_detail', 'It stays on its items and in their totals; no new item takes it. It can be brought back.');
    }

    public function restore(TaxTag $tag): RedirectResponse
    {
        $this->tags->restore($tag);

        return redirect()->route('taxes.tags')->with('status', "Brought back {$tag->name}.");
    }

    public function destroy(TaxTag $tag): RedirectResponse
    {
        return $this->orBack(function () use ($tag): RedirectResponse {
            $name = $tag->name;
            $this->tags->delete($tag);

            return redirect()->route('taxes.tags')->with('status', "Deleted the tag {$name}.");
        });
    }

    /** @return array{name: string, purpose: string, note?: string|null} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'purpose' => ['required', ValidationRule::enum(TagPurpose::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'name.required' => 'Give the tag a name.',
            'name.max' => 'A tag\'s name is at most 100 characters.',
            'purpose.required' => 'Choose what the tag is for.',
            'purpose.enum' => 'Choose what the tag is for.',
        ]);
    }
}

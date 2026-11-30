<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\PlannedItem;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Plan\CashFlow\PlannedItems;
use App\Support\DateOnly;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Budget › Bills › one-time items (Keep 0.4, X9; mockup XM42): a date, an
 * account, an amount in or out, a name, a category or a transfer account;
 * counted in cash flow until linked to the transaction that paid it.
 */
class PlannedItemController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly PlannedItems $planned,
        private readonly CategoryService $categories,
    ) {}

    public function create(): View
    {
        return view('bills.once-form', $this->form(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($values): RedirectResponse {
            $item = $this->planned->add($values);

            return redirect()->route('bills.index')->with('status', "Added {$item->name}: {$item->amount()->formatSigned()} on ".Show::shortDay($item->date).'.');
        });
    }

    public function edit(PlannedItem $planned): View
    {
        return view('bills.once-form', $this->form($planned));
    }

    public function update(Request $request, PlannedItem $planned): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($planned, $values): RedirectResponse {
            $this->planned->update($planned, $values);

            return redirect()->route('bills.index')->with('status', "Saved {$planned->name}.");
        });
    }

    public function destroy(PlannedItem $planned): RedirectResponse
    {
        $name = $planned->name;
        $this->planned->delete($planned);

        return redirect()->route('bills.index')->with('status', "Deleted {$name}.");
    }

    /** Link the payment: the account's transactions the same way, from 30 days before its date to today. */
    public function link(PlannedItem $planned): View
    {
        $today = DateOnly::today();
        $from = $planned->date->subDays(30)->format('Y-m-d');
        $to = max($today->format('Y-m-d'), $planned->date->format('Y-m-d'));
        $rows = Transaction::query()->where('account_id', $planned->account_id)->whereBetween('date', [$from, $to])
            ->where('amount_minor', $planned->amount_minor < 0 ? '<' : '>', 0)->orderBy('date')->orderBy('id')->get();
        $near = static fn (Transaction $t): bool => abs(abs($t->amount_minor) - abs($planned->amount_minor)) * 100 <= abs($planned->amount_minor) * 20;

        return view('bills.once-link', [
            'planned' => $planned,
            'from' => $from,
            'to' => $to,
            'rows' => $rows->filter($near)->merge($rows->reject($near))->values(),
        ]);
    }

    public function saveLink(Request $request, PlannedItem $planned): RedirectResponse
    {
        $data = $request->validate(['transaction' => ['nullable', 'integer']]);
        $transaction = isset($data['transaction']) ? Transaction::query()->find($data['transaction']) : null;

        return $this->orBack(function () use ($planned, $transaction): RedirectResponse {
            $this->planned->link($planned, $transaction);

            return redirect()->route('bills.index')->with('status', $transaction === null ? "{$planned->name} is expected again." : "{$planned->name} is done: it left cash flow.");
        }, 'transaction');
    }

    /** @return array<string, mixed> */
    private function form(?PlannedItem $item): array
    {
        return [
            'item' => $item,
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'categories' => $this->categories->choosable(),
            'values' => [
                'name' => old('name', $item?->name ?? ''),
                'date' => old('date', $item?->date->format('Y-m-d') ?? DateOnly::today()->addDay()->format('Y-m-d')),
                'account' => old('account', $item?->account_id),
                'direction' => old('direction', $item === null || $item->amount_minor < 0 ? 'out' : 'in'),
                'amount' => old('amount', $item === null ? '' : $item->amount()->abs()->toPlainString()),
                'category' => old('category', $item?->category_id),
                'transfer' => old('transfer', $item?->transfer_account_id),
            ],
        ];
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function validated(Request $request): array|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'date' => ['required', 'date_format:Y-m-d'],
            'account' => ['required', 'integer', ValidationRule::exists('accounts', 'id')],
            'direction' => ['required', ValidationRule::in(['in', 'out'])],
            'amount' => ['required', 'string', 'max:40'],
            'category' => ['nullable', 'integer', ValidationRule::exists('categories', 'id')],
            'transfer' => ['nullable', 'integer', ValidationRule::exists('accounts', 'id')],
        ], [
            'name.required' => 'Enter a name for it, such as "Car registration".',
            'date.required' => 'Choose the date it is expected.',
            'date.date_format' => 'Choose the date it is expected.',
            'account.required' => 'Choose the account it is paid from or into.',
            'amount.required' => 'Enter the amount.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount'])->abs();
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return [
            'name' => $data['name'],
            'date' => $data['date'],
            'account_id' => (int) $data['account'],
            'amount' => $data['direction'] === 'out' ? $amount->negated() : $amount,
            'category_id' => isset($data['category']) ? (int) $data['category'] : null,
            'transfer_account_id' => isset($data['transfer']) ? (int) $data['transfer'] : null,
        ];
    }
}

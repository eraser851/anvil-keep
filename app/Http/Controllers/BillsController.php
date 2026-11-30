<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\RecurringItem;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\PlannedItems;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\MonthRange;
use App\Support\Show;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Budget › Bills (Keep 0.2, plan decision V10; mockup questions VM5 and VM10):
 * the month as a grid (on a wide screen) and as a list, each bill,
 * subscription, paycheck and regular transfer on its day, paid ones with what
 * paid them, overdue ones "Not seen yet"; the next 30 days; and adding,
 * changing or cancelling an item by hand. Keep 0.4 (X9; mockups XM42 and
 * XM43): an item's "Ends on", "Skip this one" for its next date (and Undo),
 * and the one-time expected items.
 */
class BillsController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly RecurringService $recurring,
        private readonly CategoryService $categories,
        private readonly PlannedItems $planned,
        private readonly CashFlow $cashFlow,
    ) {}

    public function index(Request $request): View
    {
        $today = DateOnly::today();
        $month = Month::isValid((string) $request->query('month', '')) ? MonthRange::orNotFound((string) $request->query('month')) : Month::of($today);
        $view = $request->query('view') === 'list' ? 'list' : 'grid';
        $items = $this->recurring->active();
        $calendar = $this->recurring->calendar(Month::first($month), Month::last($month), $today);
        $coming = $this->recurring->coming($today);
        $notSeen = $this->recurring->notSeenYet($today);

        // The month grid: whole weeks, Sunday first.
        $start = Month::first($month)->startOfWeek(CarbonImmutable::SUNDAY);
        $end = Month::last($month)->endOfWeek(CarbonImmutable::SATURDAY)->startOfDay();
        $byDay = [];

        foreach ($calendar as $entry) {
            $byDay[$entry['date']->format('Y-m-d')][] = $entry;
        }

        $weeks = [];

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $weeks[intdiv((int) $start->diffInDays($day), 7)][] = $day;
        }

        return view('bills.index', [
            'month' => $month,
            'view' => $view,
            'today' => $today,
            'items' => $items,
            'calendar' => $calendar,
            'weeks' => $weeks,
            'byDay' => $byDay,
            'coming' => $coming,
            'notSeen' => $notSeen,
            'proposals' => count($this->recurring->proposals($today)),
            'skipped' => $this->recurring->skippedDates(),
            'nextExpected' => $items->mapWithKeys(fn (RecurringItem $i): array => [$i->id => $this->recurring->nextExpected($i)])->all(),
            'once' => $this->planned->all(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('bills.form', $this->form(null, $request));
    }

    public function store(Request $request): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($values): RedirectResponse {
            $item = $this->recurring->add($values);

            return redirect()->route('bills.index')->with('status', "Added {$item->name}: {$item->rhythm->label()}, next on ".$item->next_date?->format('M j').'.');
        });
    }

    public function edit(Request $request, RecurringItem $item): View
    {
        return view('bills.form', $this->form($item, $request));
    }

    public function update(Request $request, RecurringItem $item): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($item, $values): RedirectResponse {
            $this->recurring->update($item, $values);

            return redirect()->route('bills.index')->with('status', "Saved {$item->name}.");
        });
    }

    public function cancel(RecurringItem $item): RedirectResponse
    {
        $this->recurring->cancel($item, DateOnly::today());

        return redirect()->route($item->kind === RecurringItem::SUBSCRIPTION ? 'subscriptions' : 'bills.index')->with('status', "Marked {$item->name} as cancelled.")
            ->with('status_detail', 'It stays in the list of cancelled ones and is no longer expected or counted.');
    }

    public function review(Request $request, RecurringItem $item): RedirectResponse
    {
        $this->recurring->setReview($item, $request->boolean('review'));

        return back()->with('status', $request->boolean('review') ? "Flagged {$item->name} for review." : "Took the review flag off {$item->name}.");
    }

    /** "Skip this one": the item's next expected date (or the date given) is no longer expected. */
    public function skip(Request $request, RecurringItem $item): RedirectResponse
    {
        $date = (string) $request->input('date', $item->next_date?->format('Y-m-d') ?? '');

        return $this->orBack(function () use ($item, $date): RedirectResponse {
            $this->recurring->skip($item, $date);

            return back()->with('status', "Skipped {$item->name} on ".Show::monthDay($date).'.')->with('status_detail', 'It is no longer expected or counted in cash flow. Undo it from the list.');
        });
    }

    public function unskip(Request $request, RecurringItem $item): RedirectResponse
    {
        $date = (string) $request->input('date', '');

        return $this->orBack(function () use ($item, $date): RedirectResponse {
            $this->recurring->unskip($item, $date);

            return back()->with('status', "{$item->name} on ".Show::monthDay($date).' is expected again.');
        });
    }

    public function destroy(RecurringItem $item): RedirectResponse
    {
        $name = $item->name;
        $this->recurring->delete($item);

        return redirect()->route('bills.index')->with('status', "Deleted {$name}.");
    }

    /** @return array<string, mixed> */
    private function form(?RecurringItem $item, Request $request): array
    {
        // "Add its payment" from cash flow (Keep 0.4): a transfer to the card or loan, its
        // next due date from its terms; the amount is never filled in.
        $payFor = $item === null && $request->query('kind') === 'transfer' ? Account::query()->find((int) $request->query('transfer')) : null;
        $reference = $payFor !== null ? $this->cashFlow->paymentReference($payFor, DateOnly::today()->format('Y-m-d')) : null;

        return [
            'item' => $item,
            'payFor' => $payFor,
            'reference' => $reference,
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'categories' => $this->categories->choosable(),
            'values' => [
                'name' => old('name', $item?->name ?? (string) $request->query('name', '')),
                'kind' => old('kind', $item?->kind ?? ($request->query('kind') === 'transfer' ? 'transfer' : RecurringItem::BILL)),
                'payee' => old('payee', $item?->payee ?? ''),
                'account' => old('account', $item?->account_id),
                'transfer' => old('transfer', $item?->transfer_account_id ?? $payFor?->id),
                'category' => old('category', $item?->category_id),
                'rhythm' => old('rhythm', $item?->rhythm->value ?? Rhythm::Monthly->value),
                'amount' => old('amount', $item === null ? '' : $item->amount()->abs()->toPlainString()),
                'about' => (bool) old('about', $item?->about ?? $payFor !== null),
                'next' => old('next', $item?->next_date?->format('Y-m-d') ?? $reference['next_due'] ?? DateOnly::today()->addDay()->format('Y-m-d')),
                'ends_on' => old('ends_on', $item?->ends_on?->format('Y-m-d') ?? ''),
            ],
        ];
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function validated(Request $request): array|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', ValidationRule::in(['bill', 'subscription', 'income', 'transfer'])],
            'payee' => ['nullable', 'string', 'max:255'],
            'account' => ['required', 'integer', ValidationRule::exists('accounts', 'id')],
            'transfer' => ['nullable', 'required_if:kind,transfer', 'integer', ValidationRule::exists('accounts', 'id')],
            'category' => ['nullable', 'integer', ValidationRule::exists('categories', 'id')],
            'rhythm' => ['required', ValidationRule::enum(Rhythm::class)],
            'amount' => ['required', 'string', 'max:40'],
            'about' => ['nullable', 'boolean'],
            'next' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'name.required' => 'Enter a name, such as Netflix or Rent.',
            'account.required' => 'Choose the account it is paid from or into.',
            'transfer.required_if' => 'Choose the account the transfer goes to.',
            'amount.required' => 'Enter the amount.',
            'next.required' => 'Choose the next date it is expected.',
            'next.date_format' => 'Choose the next date it is expected.',
            'ends_on.date_format' => 'Choose the day it ends, or leave it empty.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount'])->abs();
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        $transfer = $data['kind'] === 'transfer';

        return [
            'name' => $data['name'],
            'kind' => $transfer ? RecurringItem::BILL : $data['kind'],
            'payee' => $data['payee'] ?? null,
            'account_id' => (int) $data['account'],
            'transfer_account_id' => $transfer ? (int) $data['transfer'] : null,
            'category_id' => $transfer || ! isset($data['category']) ? null : (int) $data['category'],
            'rhythm' => Rhythm::from($data['rhythm']),
            'amount' => $amount,
            'about' => (bool) ($data['about'] ?? false),
            'next_date' => $data['next'],
            'ends_on' => $data['ends_on'] ?? null,
        ];
    }
}

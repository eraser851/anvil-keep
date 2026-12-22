<?php

namespace App\Http\Controllers;

use App\Balances\Balances;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\RecurringItem;
use App\Models\RecurringOccurrence;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Plan\CashFlow\AccountProjection;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\Projection;
use App\Plan\PlanChart;
use App\Recurring\RecurringService;
use App\Support\DateOnly;
use App\Support\Saving;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Plan › Cash flow (Keep 0.4, plan section C, decisions X5 to X8; mockups
 * XM16 to XM21): an account's or all included accounts' end-of-day
 * balances for 30, 60 or 90 days as a chart with its sentence and a table,
 * the low point, the low-balance warning and its cause, a card with no
 * payment item, an overdue bill assumed tomorrow ("It was paid", "Skip this
 * one"), each account's cushion and warning, and how it is worked out.
 */
class CashFlowController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly CashFlow $cashFlow,
        private readonly RecurringService $recurring,
        private readonly Balances $balances,
    ) {}

    public function index(Request $request): View
    {
        $today = DateOnly::today()->format('Y-m-d');
        $accounts = $this->cashFlow->accounts();

        if ($accounts->isEmpty()) {
            $all = Account::query()->active()->orderBy('id')->get();

            return view('plan.cash-flow-none', [
                'accounts' => $all,
                'balances' => $this->balances->allOn($all, $today),
            ]);
        }

        $days = (int) $request->query('days', (string) $this->cashFlow->defaultHorizon());
        $days = in_array($days, CashFlow::HORIZONS, true) ? $days : 30;
        $everyday = $request->query('shown') === '1' ? $request->boolean('everyday') : $this->cashFlow->defaultEveryday();
        $projection = $this->cashFlow->project($today, $days, $everyday);

        $chosen = (string) $request->query('account', (string) $accounts->first()->id);
        $one = $chosen === 'all' ? null : $projection->account((int) $chosen);

        if ($chosen !== 'all' && $one === null) {
            $one = $projection->accounts[0];
        }

        $query = ['account' => $one === null ? 'all' : $one->account->id, 'days' => $days, 'shown' => 1, 'everyday' => $everyday ? 1 : null];

        return view('plan.cash-flow', [
            'today' => $today,
            'projection' => $projection,
            'one' => $one,
            'query' => array_filter($query, static fn ($v): bool => $v !== null),
            'every' => $request->boolean('every'),
            'chart' => $this->chart($projection, $one),
            'cards' => $this->cashFlow->withoutPaymentItem($today),
            'left' => $this->cashFlow->notInProjection($today),
        ]);
    }

    /** Choosing the accounts cash flow counts. */
    public function choose(): View
    {
        $all = Account::query()->active()->orderBy('id')->get();

        return view('plan.cash-flow-none', ['accounts' => $all, 'balances' => $this->balances->allOn($all, DateOnly::today()->format('Y-m-d'))]);
    }

    /** Which accounts are in cash flow (the "Choose the accounts you pay from" form). */
    public function accounts(Request $request): RedirectResponse
    {
        $data = $request->validate(['in_cash_flow' => ['nullable', 'array'], 'in_cash_flow.*' => ['integer']]);
        $on = array_flip(array_map('intval', $data['in_cash_flow'] ?? []));

        // One save for them all; each keeps the cushion and warning it has by then.
        Saving::run(function () use ($on): void {
            foreach (Account::query()->active()->get() as $account) {
                $this->cashFlow->saveAccount($account, isset($on[$account->id]), Money::ofMinor($account->cushion_minor ?? 0), $account->low_balance_warning);
            }
        });

        return redirect()->route('cash-flow')->with('status', 'Saved which accounts cash flow counts.');
    }

    /** An account's line: its cushion and whether the warning is on for it. */
    public function line(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate([
            'cushion' => ['required', 'string', 'max:40'],
            'warn' => ['nullable', 'boolean'],
            'back' => ['nullable', 'array'],
        ], ['cushion.required' => 'Enter the cushion: $0.00 means below zero.']);

        try {
            $cushion = AmountParser::parse((string) $data['cushion']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['cushion' => $e->getMessage()]);
        }

        $back = array_intersect_key($data['back'] ?? [], array_flip(['account', 'days', 'shown', 'everyday']));

        return $this->orBack(function () use ($account, $cushion, $data, $back): RedirectResponse {
            // Whether cash flow counts it is not on this form: it stays as it is by then.
            Saving::run(fn () => $this->cashFlow->saveAccount($account, $account->refresh()->in_cash_flow, $cushion, (bool) ($data['warn'] ?? false)));

            return redirect()->route('cash-flow', $back)->with('status', "Saved {$account->name}'s cushion, {$cushion->format()}, and its warning.");
        }, 'cushion');
    }

    /** What happened to an overdue one: not yet, skip it, or it was paid (pick the transaction). */
    public function overdue(Request $request, RecurringItem $item): View
    {
        $today = DateOnly::today()->format('Y-m-d');
        $date = $this->overdueDate($item, (string) $request->query('date', ''), $today);
        $from = DateOnly::parse($date)->subDays(RecurringService::WINDOW)->format('Y-m-d');
        $tolerance = $item->about ? 50 : 20;

        $query = Transaction::query()->with('peer.account')->where('account_id', $item->account_id)->whereBetween('date', [$from, $today])
            ->where('amount_minor', $item->amount_minor < 0 ? '<' : '>', 0);
        $item->isTransfer() ? $query->whereNotNull('transfer_peer_id') : $query->whereNull('transfer_peer_id');
        $used = RecurringOccurrence::query()->whereNotNull('transaction_id')->pluck('transaction_id')->flip();
        $rows = $query->orderBy('date')->orderBy('id')->get()->reject(fn (Transaction $t): bool => isset($used[$t->id]))->values();
        $near = static fn (Transaction $t): bool => abs(abs($t->amount_minor) - abs($item->amount_minor)) * 100 <= abs($item->amount_minor) * $tolerance;
        $rows = $rows->filter($near)->merge($rows->reject($near))->values();

        return view('plan.overdue', [
            'item' => $item,
            'date' => $date,
            'from' => $from,
            'today' => $today,
            'rows' => $rows,
            'nearCount' => $rows->filter($near)->count(),
            'tolerance' => $tolerance,
            'next' => $this->recurring->schedule($item, DateOnly::parse($date)->addDay(), DateOnly::parse($date)->addMonthsNoOverflow(13))[0] ?? null,
        ]);
    }

    public function resolve(Request $request, RecurringItem $item): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'what' => ['required', ValidationRule::in(['wait', 'skip', 'paid'])],
            'paid_by' => ['nullable', 'required_if:what,paid', 'integer'],
        ], ['paid_by.required_if' => 'Choose the transaction that paid it.', 'what.required' => 'Choose what happened to it.']);

        return $this->orBack(function () use ($item, $data): RedirectResponse {
            $day = Show::monthDay($data['date']);

            return match ($data['what']) {
                'skip' => (function () use ($item, $data, $day): RedirectResponse {
                    $this->recurring->skip($item, $data['date']);

                    return redirect()->route('cash-flow')->with('status', "Skipped {$item->name} on {$day}.")->with('status_detail', 'It is no longer expected or counted in cash flow.');
                })(),
                'paid' => (function () use ($item, $data, $day): RedirectResponse {
                    $this->recurring->markPaid($item, $data['date'], Transaction::query()->findOrFail($data['paid_by']));

                    return redirect()->route('cash-flow')->with('status', "Marked {$item->name} on {$day} as paid.");
                })(),
                default => redirect()->route('cash-flow')->with('status', "{$item->name} is still assumed tomorrow."),
            };
        }, 'paid_by');
    }

    /** The chart for one account (its cushion dashed) or all of them added up (zero dashed). */
    private function chart(Projection $projection, ?AccountProjection $one): array
    {
        $days = $one === null ? $projection->all : array_map(static fn (array $d): array => ['date' => $d['date'], 'end' => $d['end']], $one->days);
        $low = $one === null ? $projection->allLow : $one->low;
        $lowIndex = null;
        $points = [];

        foreach ($days as $i => $d) {
            $points[] = ['label' => '', 'value' => $d['end'], 'title' => Show::shortDay($d['date']).': '.$d['end']->format()];

            if ($low !== null && $d['date'] === $low['date']) {
                $lowIndex = $i;
            }
        }

        $name = $one === null ? self::names($projection).', added up' : $one->account->name;
        $finding = $name.': the lowest end-of-day balance is '.$low['balance']->format().' on '.Show::day($low['date']).($one === null ? '.' : '; the cushion is '.$one->cushion->format().'.');
        $start = $one === null ? $projection->allStart : $one->start;
        $end = $days === [] ? $start : $days[count($days) - 1]['end'];
        $desc = 'End-of-day balance from '.Show::shortDay($projection->from).' to '.Show::shortDay($projection->to).'; '.$projection->horizon.' days; starts at '.$start->format().', ends at '.$end->format().'.';

        return PlanChart::line($points, $one === null ? Money::zero() : $one->cushion, $lowIndex, $finding, $desc, [Show::monthDay($projection->from), Show::monthDay($projection->to)]);
    }

    /** "Everyday Checking and Wallet cash". */
    public static function names(Projection $projection): string
    {
        return Show::list(array_map(static fn (AccountProjection $p): string => $p->account->name, $projection->accounts));
    }

    /** The date an overdue one was expected: the one asked for when it is overdue, else the item's next date. */
    private function overdueDate(RecurringItem $item, string $asked, string $today): string
    {
        abort_if($item->next_date === null || ! $item->isActive(), 404);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked) === 1 && $asked <= $today) {
            foreach ($this->recurring->schedule($item, $asked, $asked) as $d) {
                return $d->format('Y-m-d');
            }
        }

        return $item->next_date->format('Y-m-d');
    }
}

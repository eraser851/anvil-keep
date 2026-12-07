<?php

namespace App\Plan\Debt;

use App\Balances\Balances;
use App\Models\Account;
use App\Models\DebtPlan;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\Month;
use Illuminate\Support\Facades\DB;

/**
 * A kept plan against the ledger (Keep 0.4, plan decision X13), month by
 * month and debt by debt, from month 1 (the first full month after the
 * plan's start) to the last month that has ended. A month that hasn't ended
 * isn't tracked yet.
 *
 * For each debt in each month:
 * - the actual payment is the transfers into the debt's account dated in
 *   that month (the debt's side of each transfer). A credit that isn't a
 *   transfer is not a payment; one with no category is listed apart;
 * - the actual balance is the account's balance at the month's end, from the
 *   same function as everywhere else (App\Balances\Balances::on);
 * - "by balance": the planned balance after the month less the actual one,
 *   ahead when less is owed than planned, behind when more (the balance is
 *   the measure); beside it, "paid against planned": the actual payment less
 *   the planned one;
 * - new card spending: money out that isn't a transfer or Interest and
 *   fees, gross (refunds not netted), which explains a card's balance not
 *   falling; and the Interest and fees rows, for a loan whose interest is
 *   brought in from its statement.
 *
 * A debt the schedule has already paid off has a planned payment and
 * balance of $0.00.
 */
final class Tracking
{
    public function __construct(
        private readonly Balances $balances,
        private readonly InterestAndFees $interestAndFees,
    ) {}

    /** The plan's month 1, "YYYY-MM". */
    public static function firstMonth(DebtPlan $plan): string
    {
        return Month::next(Month::of($plan->starts_on));
    }

    /**
     * @return array{first: string, months: list<array{month: string, rows: list<TrackingRow>}>}
     */
    public function of(DebtPlan $plan, Schedule $schedule, string $today): array
    {
        $first = self::firstMonth($plan);
        $planned = [];

        foreach ($schedule->months as $m) {
            $planned[$m->month] = $m;
        }

        $accounts = Account::query()->whereIn('id', array_map(static fn (Debt $d): int => (int) $d->key, $schedule->debts))->get()->keyBy('id');
        $interestId = $this->interestAndFees->find()?->id;
        $months = [];

        for ($month = $first; Month::last($month)->format('Y-m-d') < $today; $month = Month::next($month)) {
            $rows = [];

            foreach ($schedule->debts as $debt) {
                $account = $accounts->get((int) $debt->key);

                if ($account === null) {
                    continue;
                }

                $rows[] = $this->row($account, $month, $planned[$month]->lines[$debt->key] ?? null, $interestId);
            }

            $months[] = ['month' => $month, 'rows' => $rows];
        }

        return ['first' => $first, 'months' => $months];
    }

    private function row(Account $account, string $month, ?ScheduleLine $line, ?int $interestId): TrackingRow
    {
        $from = Month::first($month)->format('Y-m-d');
        $to = Month::last($month)->format('Y-m-d');
        $in = Transaction::query()->where('account_id', $account->id)->whereBetween('date', [$from, $to])
            ->orderBy('date')->orderBy('id')
            ->get(['id', 'date', 'amount_minor', 'payee', 'category_id', 'transfer_peer_id']);
        $split = $in->isEmpty() ? [] : array_flip(
            DB::table('transaction_splits')->whereIn('transaction_id', $in->modelKeys())->distinct()->pluck('transaction_id')->map(static fn ($id): int => (int) $id)->all(),
        );

        $payments = $in->filter(static fn (Transaction $t): bool => $t->transfer_peer_id !== null && $t->amount_minor > 0)->values();
        $credits = $in->filter(static fn (Transaction $t): bool => $t->transfer_peer_id === null && $t->amount_minor > 0 && $t->category_id === null && ! isset($split[$t->id]))->values();
        $isInterest = static fn (Transaction $t): bool => $interestId !== null && $t->category_id === $interestId;
        $spending = $in->filter(static fn (Transaction $t): bool => $t->transfer_peer_id === null && $t->amount_minor < 0 && ! $isInterest($t));
        $interest = $in->filter($isInterest)->values();

        $owed = ($this->balances->on($account, $to) ?? Money::zero())->negated();
        $plannedAfter = $line?->after ?? Money::zero();
        $plannedPayment = $line?->payment ?? Money::zero();
        $actualPayment = Money::ofMinor((int) $payments->sum('amount_minor'));

        return new TrackingRow(
            account: $account,
            month: $month,
            plannedPayment: $plannedPayment,
            plannedMinimum: $line?->minimum ?? Money::zero(),
            plannedInterest: $line?->interest ?? Money::zero(),
            actualPayment: $actualPayment,
            plannedBalance: $plannedAfter,
            actualBalance: $owed,
            newSpending: Money::ofMinor(-(int) $spending->sum('amount_minor')),
            payments: $payments->all(),
            credits: $credits->all(),
            interestRows: $interest->all(),
        );
    }
}

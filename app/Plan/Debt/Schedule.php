<?php

namespace App\Plan\Debt;

use App\Money\Money;
use InvalidArgumentException;

/**
 * A debt payoff schedule, month by month and debt by debt, in whole cents
 * (Keep 0.4, plan decisions X10 to X12). It is arithmetic on the numbers
 * given: it says what the order and the amount lead to, not what to pay.
 *
 * Month 1 is the first full calendar month after the start date; what
 * happens between the start date and month 1 is not scheduled. Each month:
 *
 * 1. each debt still owed, in order, gets that month's interest on the
 *    balance carried in (App\Plan\Debt\Interest), added to its balance;
 * 2. each gets its minimum (App\Plan\Debt\Minimum), worked out on the
 *    balance after interest, or its whole balance if smaller;
 * 3. the rest of the monthly amount goes to the first debt in the order
 *    still owed, up to its balance; anything left goes on to the next, in
 *    the same month.
 *
 * The monthly amount is month 1's minimums plus the extra amount ($0.00 or
 * more), fixed for the whole schedule, so a debt's minimum stays in it once
 * the debt is paid off. A later month whose minimums are above it (a
 * percentage minimum rising when a promotion ends) pays the minimums anyway
 * and is marked (ScheduleMonth::isMarked()). The order is fixed at the start
 * and never sorted again.
 *
 * "Minimums only" (minimumsOnly()) pays each debt its minimum and nothing
 * more, as a baseline.
 *
 * A schedule stops without the debts paid off ("never paid off") when the
 * total owed has not fallen for 12 months in a row (each month's total not
 * lower than the month before's), or after 600 months; the months up to
 * then are kept.
 */
final class Schedule
{
    public const MAX_MONTHS = 600;

    /** Months in a row without the total owed falling before a schedule stops. */
    public const FLAT_MONTHS = 12;

    public const STOPPED_NOT_FALLING = 'not-falling';

    public const STOPPED_AT_LIMIT = 'limit';

    /**
     * @param  list<Debt>  $debts  in the schedule's order
     * @param  list<ScheduleMonth>  $months
     * @param  array<int|string, string>  $payoff  debt key => the month it reaches $0.00, in the order they do
     */
    private function __construct(
        /** The start date, "YYYY-MM-DD". */
        public readonly string $starts,
        /** The order, or null for minimums only. */
        public readonly ?Order $order,
        public readonly array $debts,
        public readonly Money $extra,
        /** The monthly amount: month 1's minimums plus the extra (for minimums only, month 1's minimums). */
        public readonly Money $budget,
        public readonly array $months,
        public readonly bool $neverEnds,
        /** STOPPED_NOT_FALLING or STOPPED_AT_LIMIT when the schedule never ends, else null. */
        public readonly ?string $stopReason,
        public readonly Money $totalInterest,
        public readonly Money $totalPaid,
        public readonly array $payoff,
    ) {}

    /**
     * A schedule in one of the three orders. For Order::Custom the debts are
     * taken in the order given.
     *
     * @param  list<Debt>  $debts
     */
    public static function of(array $debts, Order $order, Money $extra, string $starts): self
    {
        if ($extra->isNegative()) {
            throw new InvalidArgumentException('The extra amount must be $0.00 or more.');
        }

        return self::work(self::ordered($debts, $order), $order, $extra, $starts, false);
    }

    /**
     * Each debt paid its minimum and nothing more, as a baseline.
     *
     * @param  list<Debt>  $debts
     */
    public static function minimumsOnly(array $debts, string $starts): self
    {
        return self::work(self::ordered($debts, Order::Snowball), null, Money::zero(), $starts, true);
    }

    /** @return list<int|string> the debts' keys in the schedule's order */
    public function order(): array
    {
        return array_map(static fn (Debt $d): int|string => $d->key, $this->debts);
    }

    /** The number of months to the month the last debt reaches $0.00, or null when it never does. */
    public function monthsToDebtFree(): ?int
    {
        return $this->neverEnds ? null : count($this->months);
    }

    /** The month ("YYYY-MM") the last debt reaches $0.00, or null when it never does. */
    public function debtFreeMonth(): ?string
    {
        return $this->neverEnds ? null : $this->months[count($this->months) - 1]->month;
    }

    /** @return list<ScheduleMonth> the months whose minimums were above the monthly amount */
    public function markedMonths(): array
    {
        return array_values(array_filter($this->months, static fn (ScheduleMonth $m): bool => $m->isMarked()));
    }

    /** @return list<int|string> the debts whose rate "can change": the schedule keeps it as typed */
    public function rateCanChange(): array
    {
        return array_values(array_map(static fn (Debt $d): int|string => $d->key, array_filter($this->debts, static fn (Debt $d): bool => $d->terms->rateCanChange)));
    }

    /** @return list<int|string> the debts with a promotional rate */
    public function promotional(): array
    {
        return array_values(array_map(static fn (Debt $d): int|string => $d->key, array_filter($this->debts, static fn (Debt $d): bool => $d->terms->promoUntil !== null)));
    }

    // ---------------------------------------------------------------------

    /**
     * @param  list<Debt>  $debts
     * @return list<Debt>
     */
    private static function ordered(array $debts, Order $order): array
    {
        if ($debts === []) {
            throw new InvalidArgumentException('A schedule needs at least one debt.');
        }

        $keys = array_map(static fn (Debt $d): string => (string) $d->key, $debts);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('Each debt can be in a schedule once.');
        }

        $list = array_values($debts);
        if ($order === Order::Custom) {
            return $list;
        }

        usort($list, static function (Debt $a, Debt $b) use ($order): int {
            $byBalance = $a->owed->compareTo($b->owed);
            $byRate = $b->terms->aprMilli <=> $a->terms->aprMilli;
            $byName = strcasecmp($a->name, $b->name) ?: strcmp((string) $a->key, (string) $b->key);

            return $order === Order::Snowball
                ? ($byBalance ?: $byRate ?: $byName)
                : ($byRate ?: $byBalance ?: $byName);
        });

        return $list;
    }

    /** @param  list<Debt>  $debts  in order */
    private static function work(array $debts, ?Order $order, Money $extra, string $starts, bool $minimumsOnly): self
    {
        $first = Months::add(Months::of($starts), 1);

        /** @var array<int|string, Money> $owed */
        $owed = [];
        foreach ($debts as $debt) {
            $owed[$debt->key] = $debt->owed;
        }

        $months = [];
        $payoff = [];
        $budget = null;
        $totalInterest = Money::zero();
        $totalPaid = Money::zero();
        $notFalling = 0;
        $stopReason = null;

        for ($i = 0; $i < self::MAX_MONTHS; $i++) {
            $month = Months::add($first, $i);
            $before = Money::sum($owed);

            // 1. Interest on the balance carried in, then 2. the minimum on the balance after it.
            $carried = [];
            $interest = [];
            $minimum = [];
            $minimums = Money::zero();
            $rates = [];
            foreach ($debts as $debt) {
                $k = $debt->key;
                if (! $owed[$k]->isPositive()) {
                    continue;
                }
                $carried[$k] = $owed[$k];
                $it = Interest::forMonth($debt->terms, $owed[$k], $month);
                $interest[$k] = $it->amount;
                $rates[$k] = [$it->aprMilli, $it->promotional];
                $owed[$k] = $owed[$k]->plus($it->amount);
                $totalInterest = $totalInterest->plus($it->amount);
                $minimum[$k] = Minimum::forMonth($debt->terms, $owed[$k], $it->amount);
                $minimums = $minimums->plus($minimum[$k]);
            }

            // Month 1 sets the monthly amount; it can never be below month 1's minimums.
            $budget ??= $minimums->plus($extra);
            $available = $minimumsOnly ? $minimums : $budget;

            // A later month whose minimums are above the monthly amount pays them anyway, marked.
            $overBy = ! $minimumsOnly && $available->compareTo($minimums) < 0 ? $minimums->minus($available) : Money::zero();
            if ($overBy->isPositive()) {
                $available = $minimums;
            }

            $payment = [];
            foreach ($minimum as $k => $m) {
                $payment[$k] = $m;
                $owed[$k] = $owed[$k]->minus($m);
                $available = $available->minus($m);
            }

            // 3. The rest, in order, up to each balance, in the same month.
            if (! $minimumsOnly) {
                foreach ($debts as $debt) {
                    $k = $debt->key;
                    if (! isset($payment[$k]) || ! $available->isPositive() || ! $owed[$k]->isPositive()) {
                        continue;
                    }
                    $more = $available->compareTo($owed[$k]) < 0 ? $available : $owed[$k];
                    $payment[$k] = $payment[$k]->plus($more);
                    $owed[$k] = $owed[$k]->minus($more);
                    $available = $available->minus($more);
                }
            }

            $lines = [];
            foreach ($debts as $debt) {
                $k = $debt->key;
                if (! isset($carried[$k])) {
                    continue;
                }
                $lines[$k] = new ScheduleLine($k, $carried[$k], $interest[$k], $rates[$k][0], $rates[$k][1], $minimum[$k], $payment[$k], $owed[$k]);
                $totalPaid = $totalPaid->plus($payment[$k]);
                if ($owed[$k]->isZero() && ! isset($payoff[$k])) {
                    $payoff[$k] = $month;
                }
            }

            $after = Money::sum($owed);
            $months[] = new ScheduleMonth(
                $month,
                $lines,
                Money::sum($interest),
                Money::sum($payment),
                $after,
                $minimumsOnly ? $minimums : $budget,
                $minimums,
                $available,
                $overBy,
            );

            if ($after->isZero()) {
                break;
            }

            $notFalling = $after->compareTo($before) >= 0 ? $notFalling + 1 : 0;
            if ($notFalling >= self::FLAT_MONTHS) {
                $stopReason = self::STOPPED_NOT_FALLING;
                break;
            }

            if ($i === self::MAX_MONTHS - 1) {
                $stopReason = self::STOPPED_AT_LIMIT;
            }
        }

        return new self(
            $starts,
            $order,
            $debts,
            $extra,
            $budget ?? Money::zero(),
            $months,
            $stopReason !== null,
            $stopReason,
            $totalInterest,
            $totalPaid,
            $payoff,
        );
    }
}

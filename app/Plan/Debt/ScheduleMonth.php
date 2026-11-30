<?php

namespace App\Plan\Debt;

use App\Money\Money;

/**
 * One month of a schedule: a line for each debt still owed at its start (in
 * the schedule's order, keyed by the debt's key), the month's totals, the
 * monthly amount (for minimums only: that month's minimums), what of it was
 * not needed (only in the month the last debt is paid off), and, for a month
 * whose minimums are above the monthly amount, by how much: those minimums
 * are paid anyway and the month is marked.
 */
final readonly class ScheduleMonth
{
    /**
     * @param  array<int|string, ScheduleLine>  $lines
     */
    public function __construct(
        /** "YYYY-MM" */
        public string $month,
        public array $lines,
        public Money $interest,
        public Money $payment,
        public Money $owedAfter,
        public Money $budget,
        public Money $minimums,
        public Money $unspent,
        public Money $overBy,
    ) {}

    /** Whether the month's minimums were above the monthly amount and were paid anyway. */
    public function isMarked(): bool
    {
        return $this->overBy->isPositive();
    }
}

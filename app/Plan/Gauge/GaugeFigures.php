<?php

namespace App\Plan\Gauge;

use App\Models\Goal;
use App\Money\Money;

/**
 * The emergency-fund gauge on a day (Keep 0.4, plan section B): how many
 * months of essential spending the emergency money covers. Worked out each
 * time, never stored.
 */
final class GaugeFigures
{
    /** No goal is marked as the emergency fund. */
    public const NO_GOAL = 'no goal';

    /** The essential categories have never been saved: the suggested set is offered. */
    public const FIRST_USE = 'first use';

    /** Fewer than 3 complete months of history and no typed figure. */
    public const SHORT_HISTORY = 'short history';

    /** The monthly figure is zero: no number. */
    public const NO_ESSENTIAL = 'no essential spending';

    public const READY = 'ready';

    /**
     * @param  list<array{month: string, categories: array<int, Money>, loans: Money, loan_rows: list<array{date: string, amount: Money, item: string, account: string}>, essential: Money}>  $rows  the months behind the history figure
     */
    public function __construct(
        public readonly string $state,
        public readonly ?Goal $goal,
        public readonly Money $money,
        /** history, budget or typed: where the monthly figure comes from. */
        public readonly string $source,
        /** The monthly figure in use; null when there is none. */
        public readonly ?Money $monthly,
        /** From the history, whatever the source (null under 3 months). */
        public readonly ?Money $historyMonthly,
        /** How many complete months the history figure is from (at most 6). */
        public readonly int $historyMonths,
        /** Complete months of history there are (since the first transaction's month). */
        public readonly int $monthsAvailable,
        public readonly array $rows,
        public readonly Money $sum,
        /** Months covered, in tenths, rounded down; null with no number. */
        public readonly ?int $tenths,
        /** The target in months, the goal's own; null with none. */
        public readonly ?int $targetMonths,
        /** The target as an amount: the months times the monthly figure, or the goal's amount. */
        public readonly ?Money $targetAmount,
        /** The target's place on the bar, in tenths of a month. */
        public readonly ?int $targetTenths,
        public readonly ?Money $typed,
        public readonly ?string $typedOn,
        /** From the budget, for the source choice: the essential categories' amounts and the loans' payment items. */
        public readonly ?Money $budgetMonthly,
    ) {}

    /** "1.7": the months covered, one decimal. */
    public function months(): ?string
    {
        return $this->tenths === null ? null : self::tenths($this->tenths);
    }

    public static function tenths(int $tenths): string
    {
        return intdiv($tenths, 10).'.'.($tenths % 10);
    }

    /** Below the target (in months, or as an amount), said in words. */
    public function belowTarget(): ?bool
    {
        if ($this->targetAmount === null) {
            return null;
        }

        return $this->money->compareTo($this->targetAmount) < 0;
    }

    /** What is left to the target, never below zero. */
    public function toTarget(): ?Money
    {
        if ($this->targetAmount === null) {
            return null;
        }

        return $this->money->compareTo($this->targetAmount) >= 0 ? Money::zero() : $this->targetAmount->minus($this->money);
    }
}

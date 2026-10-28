<?php

namespace App\Budget;

use App\Models\BudgetMove;
use App\Models\Category;
use App\Money\Money;

/**
 * A month in envelope mode (plan decision V3, mockup question VM3): "To
 * assign" is the month's money in, plus what was not assigned last month,
 * less what is assigned this month. Every category rolls over; overspending
 * stays red until money is moved to cover it.
 */
final class EnvelopeMonth
{
    /**
     * @param  list<array{category: Category, carriedIn: Money, assigned: Money, moved: Money, spent: Money, available: Money}>  $lines
     * @param  list<BudgetMove>  $moves  this month's moves between categories and from To assign
     */
    public function __construct(
        public readonly string $month,
        public readonly bool $budgeted,
        public readonly Money $moneyIn,
        public readonly Money $needsCategoryIn,
        public readonly Money $toAssignCarriedIn,
        public readonly Money $returned,
        public readonly Money $assigned,
        public readonly Money $toAssign,
        public readonly array $lines,
        public readonly array $moves,
    ) {}

    /** @return list<array{category: Category, carriedIn: Money, assigned: Money, moved: Money, spent: Money, available: Money}> */
    public function overspent(): array
    {
        return array_values(array_filter($this->lines, static fn (array $l): bool => $l['available']->isNegative()));
    }

    /** @return array{category: Category, carriedIn: Money, assigned: Money, moved: Money, spent: Money, available: Money}|null */
    public function line(string $label): ?array
    {
        foreach ($this->lines as $line) {
            if ($line['category']->label() === $label) {
                return $line;
            }
        }

        return null;
    }
}

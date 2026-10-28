<?php

namespace App\Budget;

use App\Models\Category;
use App\Money\Money;

/**
 * One category of a month's budget (classic): what it has, what came in from
 * last month when it rolls over, what was spent, and what is left.
 */
final class BudgetLine
{
    public function __construct(
        public readonly Category $category,
        public readonly Money $budgeted,
        public readonly bool $rollover,
        public readonly Money $carriedIn,
        public readonly Money $available,
        public readonly Money $spent,
        public readonly Money $left,
    ) {}

    /** What carries into next month: what is left when it rolls over, otherwise nothing. */
    public function carriedOut(): Money
    {
        return $this->rollover ? $this->left : Money::zero();
    }

    public function isOver(): bool
    {
        return $this->left->isNegative();
    }
}

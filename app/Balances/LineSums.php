<?php

namespace App\Balances;

use App\Money\Money;

/**
 * What App\Balances\Lines adds up: each category's signed total, and the
 * money that needs a category, in and out, as plus amounts.
 */
final class LineSums
{
    /**
     * @param  array<int, Money>  $byCategory  category id => signed total (minus is money out)
     */
    public function __construct(
        public readonly array $byCategory,
        public readonly Money $uncategorizedIn,
        public readonly Money $uncategorizedOut,
    ) {}

    /** A category's signed total, zero when it has none. */
    public function of(int $categoryId): Money
    {
        return $this->byCategory[$categoryId] ?? Money::zero();
    }

    /** A money-out category's spending: its total turned round, so spending is plus and a refund lowers it. */
    public function spent(int $categoryId): Money
    {
        return $this->of($categoryId)->negated();
    }
}

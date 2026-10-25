<?php

namespace App\Balances;

use App\Money\Money;

/**
 * A month's money in and out by category, largest first, transfers left out.
 */
final class SpendingMonth
{
    public readonly Money $totalIn;

    public readonly Money $totalOut;

    /**
     * @param  list<CategoryTotal>  $out
     * @param  list<CategoryTotal>  $in
     */
    public function __construct(
        public readonly int $year,
        public readonly int $month,
        public readonly array $out,
        public readonly array $in,
    ) {
        $this->totalOut = Money::sum(array_map(static fn (CategoryTotal $t): Money => $t->amount, $out));
        $this->totalIn = Money::sum(array_map(static fn (CategoryTotal $t): Money => $t->amount, $in));
    }

    /** Money in less money out. */
    public function leftOver(): Money
    {
        return $this->totalIn->minus($this->totalOut);
    }
}

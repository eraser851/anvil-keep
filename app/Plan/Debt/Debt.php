<?php

namespace App\Plan\Debt;

use App\Money\Money;
use InvalidArgumentException;

/**
 * One debt as a schedule starts it: a key (the account's id in Keep), its
 * name (for the orders' last tie-break and for display), what is owed at
 * the end of the plan's start date as a plus amount, and its terms then.
 */
final readonly class Debt
{
    public function __construct(
        public int|string $key,
        public string $name,
        public Money $owed,
        public Terms $terms,
    ) {
        if (! $owed->isPositive()) {
            throw new InvalidArgumentException("{$name} has nothing owed, so it is not a debt to schedule.");
        }
    }
}

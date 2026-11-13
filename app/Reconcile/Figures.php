<?php

namespace App\Reconcile;

use App\Money\Money;

/**
 * The three figures of a reconciliation (mockup recon-working): what the
 * statement says, the ticked balance (the last statement's closing balance,
 * or the account's opening balance, plus what is ticked) and the difference
 * between them (the statement's less the ticked: plus when the statement
 * says more).
 */
final class Figures
{
    public function __construct(
        public readonly Money $statement,
        public readonly Money $start,
        public readonly Money $ticked,
        public readonly int $tickedCount,
        public readonly int $listed,
    ) {}

    public function difference(): Money
    {
        return $this->statement->minus($this->ticked);
    }

    public function matches(): bool
    {
        return $this->difference()->isZero();
    }

    /** "The statement says more", "The statement says less" or "Nothing left to find". */
    public function differenceWords(): string
    {
        $difference = $this->difference();

        return match (true) {
            $difference->isZero() => 'Nothing left to find',
            $difference->isPositive() => 'The statement says more',
            default => 'The statement says less',
        };
    }
}

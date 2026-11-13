<?php

namespace App\Reconcile;

use App\Models\Transaction;
use App\Money\Money;

/**
 * Help with a difference (Keep 0.3, mockup question WM4): what may be
 * missing, in four kinds, in this order:
 *
 * 1. rows whose amount is the difference: an unticked one to tick, or a
 *    ticked one ticked by mistake;
 * 2. two ticked rows with the same amount at most 5 days apart, when
 *    unticking one would close the difference (a duplicate);
 * 3. when the difference divides by 9, "two figures may be swapped": the
 *    balance you typed (and the balance it may be), then the ticked rows
 *    where swapping two neighbouring digits would close it;
 * 4. unticked rows dated in the statement's last 5 days, which may be on the
 *    next statement.
 *
 * Keep never adds a transaction to make it match (W6).
 */
final class Help
{
    /**
     * @param  list<array{transaction: Transaction, ticked: bool}>  $amountIsTheDifference
     * @param  list<array{0: Transaction, 1: Transaction}>  $duplicates
     * @param  list<array{transaction: Transaction, may_say: Money}>|null  $swappedRows  null when the difference doesn't divide by 9
     * @param  Money|null  $balanceMayBe  the typed balance with two neighbouring digits swapped, when that closes the difference
     * @param  list<Transaction>  $untickedNearTheDate
     */
    public function __construct(
        public readonly Money $difference,
        public readonly array $amountIsTheDifference,
        public readonly array $duplicates,
        public readonly ?array $swappedRows,
        public readonly Money $typedBalance,
        public readonly ?Money $balanceMayBe,
        public readonly array $untickedNearTheDate,
    ) {}

    public function figuresMaySwap(): bool
    {
        return $this->swappedRows !== null;
    }

    public function isEmpty(): bool
    {
        return $this->amountIsTheDifference === [] && $this->duplicates === [] && $this->swappedRows === null && $this->untickedNearTheDate === [];
    }
}

<?php

namespace App\Plan\Debt;

use App\Accounts\AccountKind;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\Money;

/**
 * One debt in one tracked month (App\Plan\Debt\Tracking): planned against
 * actual, by balance and by payment. Owed amounts are plus.
 */
final readonly class TrackingRow
{
    /**
     * @param  list<Transaction>  $payments  the transfers into the account in the month
     * @param  list<Transaction>  $credits  credits with no category, not counted as payments
     * @param  list<Transaction>  $interestRows  rows in Interest and fees
     */
    public function __construct(
        public Account $account,
        public string $month,
        public Money $plannedPayment,
        public Money $plannedMinimum,
        public Money $plannedInterest,
        public Money $actualPayment,
        public Money $plannedBalance,
        public Money $actualBalance,
        public Money $newSpending,
        public array $payments,
        public array $credits,
        public array $interestRows,
    ) {}

    /** Plus: less is owed than planned. */
    public function difference(): Money
    {
        return $this->plannedBalance->minus($this->actualBalance);
    }

    public function aheadBy(): Money
    {
        $d = $this->difference();

        return $d->isPositive() ? $d : Money::zero();
    }

    public function behindBy(): Money
    {
        $d = $this->difference();

        return $d->isNegative() ? $d->negated() : Money::zero();
    }

    /** The actual payment less the planned one. */
    public function paidAgainstPlanned(): Money
    {
        return $this->actualPayment->minus($this->plannedPayment);
    }

    public function creditsTotal(): Money
    {
        return Money::ofMinor(array_sum(array_map(static fn (Transaction $t): int => $t->amount_minor, $this->credits)));
    }

    public function interestRecorded(): Money
    {
        return Money::ofMinor(-array_sum(array_map(static fn (Transaction $t): int => $t->amount_minor, $this->interestRows)));
    }

    public function isCard(): bool
    {
        return $this->account->kind === AccountKind::Credit;
    }

    /**
     * A loan that looks ahead only because its interest isn't recorded: its
     * balance falls by the whole payment (no Interest and fees row in the
     * month while the plan charged interest).
     */
    public function interestNotRecorded(): bool
    {
        return $this->account->kind === AccountKind::Loan && $this->plannedInterest->isPositive() && $this->interestRows === [];
    }
}

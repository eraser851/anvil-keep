<?php

namespace App\Plan\Debt;

use App\Money\Money;

/**
 * One debt in one month of a schedule: the balance carried in, that month's
 * interest (with the rate used and whether it was the promotional one), the
 * minimum worked out on the balance after interest, what is paid (the
 * minimum and any of the rest), and the balance after. Owed amounts are plus.
 */
final readonly class ScheduleLine
{
    public function __construct(
        public int|string $key,
        public Money $carriedIn,
        public Money $interest,
        public int $aprMilli,
        public bool $promotional,
        public Money $minimum,
        public Money $payment,
        public Money $after,
    ) {}

    /** Whether the debt reaches $0.00 in this month. */
    public function paidOff(): bool
    {
        return $this->after->isZero();
    }
}

<?php

namespace App\Plan\CashFlow;

use App\Money\Money;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * An account's everyday spending (Keep 0.4, X6): money out over the last 90
 * days ending yesterday (or the days since the account opened, when fewer)
 * that is not a transfer, a recurring item's payment or a one-time item's
 * payment. Gross: refunds are not netted against it.
 */
final class Everyday
{
    public function __construct(
        public readonly string $start,
        public readonly string $end,
        /** The days it is from: 90, or fewer for a newer account. */
        public readonly int $days,
        /** Minus: money out. */
        public readonly Money $total,
        public readonly int $count,
        /** The recurring items' payments left out (minus). */
        public readonly Money $excludedRecurring,
        /** Money in that is not income, not netted (plus). */
        public readonly Money $refundsNotCounted,
    ) {}

    /** Everyday spending through day d of the projection: total x d / days, half up, so the days add up with no drift. */
    public function through(int $day): Money
    {
        return Money::ofMinor(BigInteger::of($this->total->minor())->multipliedBy($day)->dividedBy(max(1, $this->days), RoundingMode::HalfUp));
    }

    /** About a day's amount, for the sentence ("$43.83 a day, give or take a cent"). */
    public function perDay(): Money
    {
        return $this->through(1);
    }

    public function isShort(): bool
    {
        return $this->days < CashFlow::EVERYDAY_DAYS;
    }
}

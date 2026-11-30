<?php

namespace App\Plan\Debt;

use App\Money\Money;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * One month's interest on one debt (Keep 0.4, plan decision X10): worked
 * once per debt per month on the balance carried into the month, on the
 * exact product, and rounded half up to the cent (away from zero, the rule
 * of BudgetService::halfUp()). With the rate in thousandths of a percent:
 *
 *     monthly = balance x rate / 1,200,000
 *     daily   = balance x rate x the days in the calendar month / 36,500,000
 *     none    = nothing
 *
 * The month uses the promotional rate when its last day is on or before the
 * promotion's last day, the regular rate after. Interest is added to the
 * balance before that month's payment (App\Plan\Debt\Schedule).
 */
final readonly class Interest
{
    private const MONTHLY_DIVISOR = 1_200_000;

    private const DAILY_DIVISOR = 36_500_000;

    private function __construct(
        public Money $amount,
        /** The rate the month used, in thousandths of a percent (0 for no interest). */
        public int $aprMilli,
        /** Whether the month used the promotional rate. */
        public bool $promotional,
    ) {}

    /** The interest on what is owed (a plus amount) in a month ("YYYY-MM"). */
    public static function forMonth(Terms $terms, Money $owed, string $month): self
    {
        if ($terms->method === InterestMethod::None) {
            return new self(Money::zero(), 0, false);
        }

        [$rate, $promotional] = $terms->rateFor($month);

        if ($rate === 0 || ! $owed->isPositive()) {
            return new self(Money::zero(), $rate, $promotional);
        }

        $product = BigInteger::of($owed->minor())->multipliedBy($rate);
        $amount = $terms->method === InterestMethod::Monthly
            ? $product->dividedBy(self::MONTHLY_DIVISOR, RoundingMode::HalfUp)
            : $product->multipliedBy(Months::days($month))->dividedBy(self::DAILY_DIVISOR, RoundingMode::HalfUp);

        return new self(Money::ofMinor($amount), $rate, $promotional);
    }
}

<?php

namespace App\Plan\Debt;

use App\Money\Money;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * One month's minimum payment on one debt, as its terms describe it (Keep
 * 0.4, plan section D):
 *
 * - fixed: the amount typed;
 * - percent: the percentage of the balance after that month's interest,
 *   rounded half up to the cent, then at least the floor;
 * - percent plus interest: the same percentage plus that month's (already
 *   rounded) interest, then at least the floor;
 *
 * and never more than the balance owed after that month's interest.
 */
final class Minimum
{
    /** Percentages are in thousandths of a percent: 2% is 2000, so the divisor is 100,000. */
    private const PERCENT_DIVISOR = 100_000;

    /**
     * @param  Money  $owedAfterInterest  the balance owed after this month's interest (a plus amount)
     * @param  Money  $interest  this month's interest on the debt
     */
    public static function forMonth(Terms $terms, Money $owedAfterInterest, Money $interest): Money
    {
        if ($terms->minimumRule === MinimumRule::Fixed) {
            $minimum = $terms->minimumAmount ?? Money::zero();
        } else {
            $minimum = Money::ofMinor(BigInteger::of($owedAfterInterest->minor())
                ->multipliedBy((int) $terms->minimumPercentMilli)
                ->dividedBy(self::PERCENT_DIVISOR, RoundingMode::HalfUp));

            if ($terms->minimumRule === MinimumRule::PercentPlusInterest) {
                $minimum = $minimum->plus($interest);
            }

            $floor = $terms->minimumFloor ?? Money::zero();
            if ($minimum->compareTo($floor) < 0) {
                $minimum = $floor;
            }
        }

        if ($minimum->compareTo($owedAfterInterest) > 0) {
            return $owedAfterInterest->isNegative() ? Money::zero() : $owedAfterInterest;
        }

        return $minimum;
    }
}

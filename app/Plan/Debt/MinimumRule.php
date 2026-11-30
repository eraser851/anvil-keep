<?php

namespace App\Plan\Debt;

/**
 * How a debt's minimum payment is worked out (Keep 0.4, plan section D), as
 * App\Plan\Debt\Minimum computes it:
 *
 * - fixed: the amount typed;
 * - percent: a percentage of the balance after that month's interest, with a
 *   floor ("2%, at least $25");
 * - percent_plus_interest: the same percentage plus that month's interest,
 *   with a floor ("1% plus interest, at least $30").
 *
 * Keep uses what was typed; how an issuer really works it out is theirs.
 */
enum MinimumRule: string
{
    case Fixed = 'fixed';
    case Percent = 'percent';
    case PercentPlusInterest = 'percent_plus_interest';
}

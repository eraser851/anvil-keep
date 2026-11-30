<?php

namespace App\Plan\Debt;

/**
 * How a debt's interest is worked out each month (Keep 0.4, plan decision
 * X10), as App\Plan\Debt\Interest computes it:
 *
 * - monthly: balance x APR / 12 / 100;
 * - daily: balance x APR / 365 / 100 x the days in that calendar month
 *   (365 in every year, leap years too);
 * - none: no interest (a loan from family, a 0% plan with no end date).
 *
 * A lender's own method can differ; the planner's page says so.
 */
enum InterestMethod: string
{
    case Monthly = 'monthly';
    case Daily = 'daily';
    case None = 'none';
}

<?php

namespace App\Plan\Debt;

/**
 * The order in which a schedule puts the money left after the minimums
 * (Keep 0.4, plan decision X12). It is fixed at the start and never sorted
 * again.
 *
 * - snowball: the smallest starting balance first; ties: the higher regular
 *   APR first, then the name;
 * - avalanche: the highest regular APR (the rate after any promotion) first;
 *   ties: the smaller starting balance first, then the name;
 * - custom: the order the debts are given in.
 *
 * Which order to use is the person's choice; Keep shows each one's figures
 * side by side and recommends none.
 */
enum Order: string
{
    case Snowball = 'snowball';
    case Avalanche = 'avalanche';
    case Custom = 'custom';
}

<?php

namespace App\Plan\Goals;

use App\Models\Goal;
use App\Money\Money;

/**
 * A goal's figures on a day (Keep 0.4, plan section A), worked out from the
 * tables each time and never stored:
 *
 * - saved, the target, what is left and the percentage (rounded down to a
 *   whole percent, so 99.6% shows 99%, never 100%);
 * - with a target date, the months left (from next month to the target's
 *   month, both counted, at least 1) and the amount needed a month (what is
 *   left over those months, rounded up to the cent); a date that has passed
 *   gives "still to save" instead;
 * - the pace: the change in saved over the last 3 complete months over 3,
 *   half up, and at that pace about how many months, rounded up;
 * - saved at each month end since the start, and today.
 */
final class GoalFigures
{
    /**
     * @param  list<string>  $paceMonths  the 3 complete months ("YYYY-MM")
     * @param  list<array{date: string, saved: Money, today: bool, short: Money|null}>  $series
     */
    public function __construct(
        public readonly Goal $goal,
        public readonly string $today,
        public readonly Money $saved,
        public readonly ?Money $target,
        /** What is left to the target, never below zero; null with no target. */
        public readonly ?Money $left,
        /** Whole percent, rounded down, at most 100; null with no target. */
        public readonly ?int $percent,
        /** Saved has reached the target: "Mark as reached" is offered (never set by itself). */
        public readonly bool $reachedOffered,
        public readonly ?int $monthsLeft,
        public readonly ?Money $needed,
        public readonly bool $datePassed,
        public readonly array $paceMonths,
        public readonly Money $paceFrom,
        public readonly Money $paceTo,
        public readonly Money $pace,
        /** At this pace, about this many months (rounded up); null when the pace is zero or less, or nothing is left. */
        public readonly ?int $aboutMonths,
        public readonly array $series,
    ) {}

    /** The pace is zero or less: "No progress in the last 3 months." */
    public function noProgress(): bool
    {
        return ! $this->pace->isPositive();
    }

    /** Whole percent of the target an amount is, rounded down, at most 100 (0 with no target). */
    public function percentOf(Money $amount): int
    {
        return Goals::percent($amount, $this->target) ?? 0;
    }
}

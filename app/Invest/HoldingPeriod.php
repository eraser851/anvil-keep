<?php

namespace App\Invest;

use InvalidArgumentException;

/**
 * Short or long term (Keep 0.5, plan decision Y8): the one place Keep decides
 * it. Keep's documented rule follows the published rule, pending the
 * preparer's confirmation:
 *
 * - the holding period starts the day after acquisition, so a sale is long
 *   term when its date is LATER than the one-year anniversary of the
 *   acquisition, and short term on the anniversary or before;
 * - the anniversary is the same day and month a year later; for an
 *   acquisition on the last day of a month it is the last day of that month a
 *   year later (Rev. Rul. 66-7, seen only as an excerpt): February 28, 2023
 *   runs to February 29, 2024, so long term starts March 1, 2024; February 29,
 *   2024 runs to February 28, 2025.
 *
 * Dates are calendar days, "YYYY-MM-DD", with no time zone. A transfer between
 * your own accounts keeps the lot's date; each reinvested lot has its own
 * date; a received coin's date is the day it was received.
 */
final class HoldingPeriod
{
    /** The term of a lot acquired on one day and sold on another. */
    public static function term(string $acquired, string $sold): Term
    {
        self::day($sold);

        return $sold > self::anniversary($acquired) ? Term::Long : Term::Short;
    }

    /** The one-year anniversary of an acquisition: the last day it is still short term. */
    public static function anniversary(string $acquired): string
    {
        [$year, $month, $day] = self::day($acquired);

        if ($day === self::daysIn($year, $month)) {
            return sprintf('%04d-%02d-%02d', $year + 1, $month, self::daysIn($year + 1, $month));
        }

        return sprintf('%04d-%02d-%02d', $year + 1, $month, $day);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function day(string $date): array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts) !== 1) {
            throw new InvalidArgumentException("\"{$date}\" is not a date (YYYY-MM-DD).");
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];

        if ($month < 1 || $month > 12 || $day < 1 || $day > self::daysIn($year, $month)) {
            throw new InvalidArgumentException("\"{$date}\" is not a day of the calendar.");
        }

        return [$year, $month, $day];
    }

    private static function daysIn(int $year, int $month): int
    {
        if ($month === 2) {
            $leap = ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;

            return $leap ? 29 : 28;
        }

        return in_array($month, [4, 6, 9, 11], true) ? 30 : 31;
    }
}

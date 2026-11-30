<?php

namespace App\Plan\Debt;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Calendar months as the planner counts them: "YYYY-MM" strings, worked out
 * on the calendar alone (no clock and no time zone is asked).
 */
final class Months
{
    /** A month from a "YYYY-MM-DD" date. */
    public static function of(string $date): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));

        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("\"{$date}\" is not a date (YYYY-MM-DD).");
        }

        return $day->format('Y-m');
    }

    /** The month k months after this one (k may be minus). */
    public static function add(string $month, int $k): string
    {
        $index = self::index($month) + $k;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /** How many days the month has. */
    public static function days(string $month): int
    {
        self::index($month);

        return (int) (new DateTimeImmutable($month.'-01', new DateTimeZone('UTC')))->format('t');
    }

    /** The month's last day, "YYYY-MM-DD". */
    public static function lastDay(string $month): string
    {
        return sprintf('%s-%02d', $month, self::days($month));
    }

    private static function index(string $month): int
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m) !== 1) {
            throw new InvalidArgumentException("\"{$month}\" is not a month (YYYY-MM).");
        }

        return (int) $m[1] * 12 + (int) $m[2] - 1;
    }
}

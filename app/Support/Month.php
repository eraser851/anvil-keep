<?php

namespace App\Support;

use Anvil\Core\Clock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A calendar month written "2026-10", as budgets and the bill calendar use it.
 * This month is the install's (Anvil\Core\Clock): on the last evening of a month
 * in Chicago it is still that month, though UTC has moved on.
 */
final class Month
{
    /** This month on the install's clock, "2026-11". */
    public static function current(): string
    {
        return Clock::month();
    }

    public static function of(DateTimeInterface|string $day): string
    {
        return substr(DateOnly::text($day), 0, 7);
    }

    public static function isValid(string $month): bool
    {
        return preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month) === 1;
    }

    public static function check(string $month): string
    {
        if (! self::isValid($month)) {
            throw new InvalidArgumentException("\"{$month}\" is not a month written as YYYY-MM.");
        }

        return $month;
    }

    public static function first(string $month): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', self::check($month).'-01', 'UTC');
    }

    public static function last(string $month): CarbonImmutable
    {
        return self::first($month)->endOfMonth()->startOfDay();
    }

    public static function add(string $month, int $months): string
    {
        return self::first($month)->addMonthsNoOverflow($months)->format('Y-m');
    }

    public static function next(string $month): string
    {
        return self::add($month, 1);
    }

    public static function previous(string $month): string
    {
        return self::add($month, -1);
    }

    /** "October 2026". */
    public static function label(string $month): string
    {
        return self::first($month)->format('F Y');
    }

    /** "October". */
    public static function name(string $month): string
    {
        return self::first($month)->format('F');
    }

    /**
     * Every month from one to another, both included.
     *
     * @return list<string>
     */
    public static function range(string $from, string $to): array
    {
        $months = [];

        for ($m = $from; $m <= $to; $m = self::next($m)) {
            $months[] = $m;
        }

        return $months;
    }
}

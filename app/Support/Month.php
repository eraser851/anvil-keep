<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A calendar month written "2026-10", as budgets and the bill calendar use it.
 */
final class Month
{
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

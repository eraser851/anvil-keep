<?php

namespace App\Support;

use App\Models\Transaction;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The months Keep shows (Keep 0.3, plan decision W5): from the month of the
 * first transaction (or this month, when that is earlier or there is none)
 * to 24 months ahead. Any other month, typed into the address, is "No such
 * month": a plain page, not years of months worked out one by one.
 */
final class MonthRange
{
    /** How many months ahead a budget or the bill calendar can be opened. */
    public const AHEAD = 24;

    /** @return array{0: string, 1: string} the first and the last month, "2026-10" */
    public static function bounds(): array
    {
        $current = Month::of(now());
        $first = Transaction::query()->min('date');
        $from = $first === null ? $current : min(Month::of(DateOnly::text((string) $first)), $current);

        return [$from, Month::add($current, self::AHEAD)];
    }

    public static function allows(string $month): bool
    {
        [$from, $to] = self::bounds();

        return Month::isValid($month) && $month >= $from && $month <= $to;
    }

    /**
     * The month, when Keep shows it; otherwise the "No such month" page.
     *
     * @throws HttpResponseException
     */
    public static function orNotFound(string $month): string
    {
        if (! self::allows($month)) {
            [$from, $to] = self::bounds();

            throw new HttpResponseException(response()->view('errors.no-such-month', [
                'month' => $month,
                'from' => Month::label($from),
                'to' => Month::label($to),
            ], 404));
        }

        return $month;
    }
}

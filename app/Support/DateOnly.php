<?php

namespace App\Support;

use Anvil\Core\Clock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A calendar day with no time and no time zone, stored as "YYYY-MM-DD".
 *
 * Laravel's own date cast stores "YYYY-MM-DD 00:00:00" on SQLite, which then
 * compares wrongly with a plain day, so every day column in Keep uses this
 * cast. A balance "on" a day runs to the end of that day (mockup question
 * KM21), which the queries express as "date <= day".
 *
 * Which day is today comes from the install's clock (Anvil\Core\Clock, the time
 * zone in Settings > General): today() is that day, in the same form as every
 * stored day. A date object given to parse() or text() is taken as written (its
 * own Y-m-d), as the clock compares a stored date; it is never moved to another
 * time zone, so a day read from the database stays that day.
 *
 * @implements CastsAttributes<CarbonImmutable, CarbonImmutable|DateTimeInterface|string>
 */
final class DateOnly implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : self::parse((string) $value);
    }

    /** @return array<string, string|null> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return [$key => $value === null ? null : self::parse($value)->format('Y-m-d')];
    }

    /** Today on the install's clock, as a stored day is: midnight, no time zone. */
    public static function today(): CarbonImmutable
    {
        return self::parse(Clock::date());
    }

    /** A day from "YYYY-MM-DD" (a time after it is ignored) or a date object. */
    public static function parse(DateTimeInterface|string $value): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value->format('Y-m-d'), 'UTC');
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($value), $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("\"{$value}\" is not a day written as YYYY-MM-DD.");
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}", 'UTC');
    }

    /** "YYYY-MM-DD" for a day. */
    public static function text(DateTimeInterface|string $value): string
    {
        return self::parse($value)->format('Y-m-d');
    }
}

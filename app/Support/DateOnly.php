<?php

namespace App\Support;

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

<?php

namespace App\Plan\Debt;

use App\Support\Show;

/**
 * A debt's terms in words, as the planner's pages show them: "22.99% a year,
 * worked daily", "2%, at least $35.00", "due the 21st".
 */
final class TermsText
{
    /** "22.99%", "6.49%", "2%", "0%": thousandths of a percent, trailing zeros dropped. */
    public static function percent(int $milli): string
    {
        $whole = intdiv($milli, 1000);
        $part = rtrim(sprintf('%03d', $milli % 1000), '0');

        return $whole.($part === '' ? '' : '.'.$part).'%';
    }

    /** "22.99% a year, worked daily", "6.49% a year, worked monthly", "No interest". */
    public static function rate(Terms $terms): string
    {
        return match ($terms->method) {
            InterestMethod::None => 'No interest',
            InterestMethod::Monthly => self::percent($terms->aprMilli).' a year, worked monthly',
            InterestMethod::Daily => self::percent($terms->aprMilli).' a year, worked daily',
        };
    }

    /** "0% until Mar 31, 2027", or null. */
    public static function promotion(Terms $terms): ?string
    {
        return $terms->promoUntil === null ? null : self::percent((int) $terms->promoAprMilli).' until '.Show::shortDay($terms->promoUntil);
    }

    /** "$40.00 minimum", "2%, at least $35.00", "1% plus interest, at least $30.00". */
    public static function minimum(Terms $terms): string
    {
        return match ($terms->minimumRule) {
            MinimumRule::Fixed => ($terms->minimumAmount?->format() ?? '$0.00').' minimum',
            MinimumRule::Percent => self::percent((int) $terms->minimumPercentMilli).', at least '.($terms->minimumFloor?->format() ?? '$0.00'),
            MinimumRule::PercentPlusInterest => self::percent((int) $terms->minimumPercentMilli).' plus interest, at least '.($terms->minimumFloor?->format() ?? '$0.00'),
        };
    }

    /** "the 21st", "the 2nd", or null. */
    public static function due(?int $day): ?string
    {
        if ($day === null) {
            return null;
        }

        $suffix = in_array($day % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th');

        return 'the '.$day.$suffix;
    }

    /** "22.99% a year, worked daily; minimum 2%, at least $35.00; due the 21st". */
    public static function summary(Terms $terms): string
    {
        $min = $terms->minimumRule === MinimumRule::Fixed ? self::minimum($terms) : 'minimum '.self::minimum($terms);
        $parts = [self::rate($terms)];

        if (($promo = self::promotion($terms)) !== null) {
            $parts[0] .= ' ('.$promo.')';
        }

        $parts[] = $min;

        if (($due = self::due($terms->dueDay)) !== null) {
            $parts[] = 'due '.$due;
        }

        return implode('; ', $parts);
    }

    /** A rate or a percentage as the form shows it again: 22990 is "22.99". */
    public static function typed(?int $milli): string
    {
        return $milli === null ? '' : rtrim(rtrim(sprintf('%d.%03d', intdiv($milli, 1000), $milli % 1000), '0'), '.');
    }

    /**
     * A percentage typed ("22.99", "22.99%", "2") as thousandths of a
     * percent, or null when it isn't one: up to three decimals, 0 to
     * $max thousandths.
     */
    public static function parsePercent(string $typed, int $max): ?int
    {
        $text = trim(str_replace([' ', '%'], '', $typed));

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,3}))?$/', $text, $m) !== 1 && preg_match('/^()\.(\d{1,3})$/', $text, $m) !== 1) {
            return null;
        }

        $milli = (int) ($m[1] === '' ? 0 : $m[1]) * 1000 + (int) str_pad($m[2] ?? '', 3, '0');

        return $milli <= $max ? $milli : null;
    }
}

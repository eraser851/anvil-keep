<?php

namespace App\Support;

use App\Money\Money;

/**
 * The meter under a budget category (mockup question VM1): spent against
 * available, as an inline SVG whose fill's width is an attribute (so the
 * strict CSP holds), in tenths of a percent. Over is full, in red.
 */
final class Meter
{
    /** The fill's width, "39.8", out of 100. */
    public static function width(Money $spent, Money $available): string
    {
        if (self::over($spent, $available)) {
            $tenths = 1000;
        } elseif (! $available->isPositive()) {
            $tenths = $spent->isPositive() ? 1000 : 0;
        } else {
            $tenths = min(1000, intdiv(max($spent->minor(), 0) * 1000, $available->minor()));
        }

        return intdiv($tenths, 10).'.'.($tenths % 10);
    }

    public static function over(Money $spent, Money $available): bool
    {
        return $spent->compareTo($available) > 0;
    }
}

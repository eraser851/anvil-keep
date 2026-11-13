<?php

namespace App\Support;

use App\Money\Money;
use DateTimeInterface;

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

    /**
     * Near the limit (Keep 0.3, mockup question WM21): 90% or more of what is
     * available spent, and not over.
     */
    public static function near(Money $spent, Money $available): bool
    {
        return $available->isPositive() && ! self::over($spent, $available)
            && $spent->minor() * 10 >= $available->minor() * 9;
    }

    /**
     * Where "today" falls in its month (Keep 0.3, the budget's pace), out of
     * 100 in tenths: October 24 is "77.4", 24 of 31 days gone.
     */
    public static function pace(DateTimeInterface $today): string
    {
        $day = (int) $today->format('j');
        $days = (int) $today->format('t');
        $tenths = intdiv(2000 * $day + $days, 2 * $days);

        return intdiv($tenths, 10).'.'.($tenths % 10);
    }
}

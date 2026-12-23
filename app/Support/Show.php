<?php

namespace App\Support;

use Anvil\Core\Clock;
use App\Money\Quantity;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\HtmlString;

/**
 * How Keep's pages write days and moments, as the mockups do: "October 24,
 * 2026", "Oct 24, 2026", "Oct 24", "Oct 24, 2026, 9:41 AM" and "Today, 9:41 AM".
 * Moments (stored in UTC) are shown on the install's clock, the time zone in
 * Settings > General (Anvil\Core\Clock); days are shown as stored.
 */
final class Show
{
    /** "October 24, 2026". */
    public static function day(DateTimeInterface|string|null $day): string
    {
        return $day === null ? '' : DateOnly::parse($day)->format('F j, Y');
    }

    /** "Oct 24, 2026". */
    public static function shortDay(DateTimeInterface|string|null $day): string
    {
        return $day === null ? '' : DateOnly::parse($day)->format('M j, Y');
    }

    /** "Oct 24", for a list within one year. */
    public static function monthDay(DateTimeInterface|string|null $day): string
    {
        return $day === null ? '' : DateOnly::parse($day)->format('M j');
    }

    /** "2026-10-24", for a <time> element and a date field. */
    public static function iso(DateTimeInterface|string|null $day): string
    {
        return $day === null ? '' : DateOnly::text($day);
    }

    /** "Oct 24, 2026, 9:41 AM". */
    public static function moment(?DateTimeInterface $moment): string
    {
        return $moment === null ? '' : self::local($moment)->format('M j, Y, g:i A');
    }

    /** "October 24, 2026 at 9:41 AM". */
    public static function longMoment(?DateTimeInterface $moment): string
    {
        return $moment === null ? '' : self::local($moment)->format('F j, Y \a\t g:i A');
    }

    /** "December 16 at 9:30 PM", for a moment of the last days. */
    public static function endedAt(DateTimeInterface $moment): string
    {
        return self::local($moment)->format('F j \a\t g:i A');
    }

    /** "Today, 9:41 AM", "Yesterday, 7:05 PM" or "Oct 3, 2026, 8:15 PM". */
    public static function relativeMoment(?DateTimeInterface $moment): string
    {
        if ($moment === null) {
            return '';
        }

        $local = self::local($moment);
        $today = Clock::today();

        return match (true) {
            $local->isSameDay($today) => 'Today, '.$local->format('g:i A'),
            $local->isSameDay($today->subDay()) => 'Yesterday, '.$local->format('g:i A'),
            default => $local->format('M j, Y, g:i A'),
        };
    }

    /** "today at 9:41 AM", "yesterday at 7:05 PM" or "on Oct 3, 2026 at 8:15 PM", inside a sentence. */
    public static function relativeAt(?DateTimeInterface $moment): string
    {
        if ($moment === null) {
            return '';
        }

        return self::relativeDay($moment).' at '.self::local($moment)->format('g:i A');
    }

    /** "today", "yesterday" or "on Oct 3, 2026", after "last import". */
    public static function relativeDay(?DateTimeInterface $moment): string
    {
        if ($moment === null) {
            return '';
        }

        $local = self::local($moment);
        $today = Clock::today();

        return match (true) {
            $local->isSameDay($today) => 'today',
            $local->isSameDay($today->subDay()) => 'yesterday',
            default => 'on '.$local->format('M j, Y'),
        };
    }

    /** "1 transaction", "42 transactions". */
    public static function count(int $count, string $one, ?string $many = null): string
    {
        return number_format($count).' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }

    /**
     * "A", "A and B", "A, B and C".
     *
     * @param  list<string>  $items
     */
    public static function list(array $items): string
    {
        $items = array_values($items);

        return match (count($items)) {
            0 => '',
            1 => $items[0],
            default => implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1],
        };
    }

    /**
     * A quantity as the investment tables show it (Keep 0.5, plan section J):
     * the whole part, then its decimals at the security's scale in their own
     * span, so a column lines up on the decimal point. No grouping inside the
     * decimals; a screen reader reads one number.
     */
    public static function quantity(Quantity|string|null $quantity, ?int $scale = null): HtmlString
    {
        if ($quantity === null || $quantity === '') {
            return new HtmlString('<span class="muted">—</span>');
        }

        $text = $quantity instanceof Quantity ? $quantity->toPlainString() : ($scale === null ? $quantity : Quantity::of($quantity, $scale)->toPlainString());
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, null);
        $places = $fraction === null ? 0 : strlen($fraction);
        $class = match (true) {
            $places > 8 => 'qf qf-18',
            $places > 6 => 'qf qf-8',
            default => 'qf',
        };

        return new HtmlString('<span class="qty">'.e($whole).($fraction === null ? '' : '<span class="'.$class.'">.'.e($fraction).'</span>').'</span>');
    }

    private static function local(DateTimeInterface $moment): CarbonImmutable
    {
        return Clock::local($moment);
    }
}

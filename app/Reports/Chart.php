<?php

namespace App\Reports;

use App\Money\Currency;
use App\Money\Money;
use App\Support\Month;
use App\Support\Show;

/**
 * The charts of the reports and of Home (Keep 0.3, plan decision W9; mockup
 * questions WM9 to WM11), worked out on the server for inline SVG: no chart
 * library and no script. This class gives each shape's place and the words
 * that go with it; the views draw them, and the stylesheet colors them through
 * classes and the theme's tokens only.
 *
 * Places are worked out in whole tenths of a pixel with integer math, from the
 * amounts in whole cents, so no floating-point number touches an amount.
 *
 * The drawings hold shapes only. Their words (the axis's amounts and the
 * months) are HTML beside and under them, which every theme, zoom and
 * contrast checker reads as text: the plot fills the drawing, the axis's
 * steps are evenly spaced from its top to its bottom, and each month has an
 * equal slot across it.
 *
 * - Money in and out: two bars a month, money in solid and money out striped
 *   (an SVG pattern), so the pair reads without color; the month that isn't
 *   over has an asterisk and is drawn lighter.
 * - Net worth: one line with a dot at each month end; the month that isn't
 *   over has a hollow dot. With investment accounts (Keep 0.5, step 12) a
 *   second line, dashed, is the investment accounts' value.
 * - Spending by category: small multiples, one row of bars per group, each on
 *   its own scale.
 */
final class Chart
{
    /** The two drawings: wide (a computer) and narrow (a phone), in pixels, and the widest bar in tenths. */
    private const SIZES = [
        'wide' => ['w' => 700, 'h' => 220, 'bar' => 260],
        'narrow' => ['w' => 300, 'h' => 200, 'bar' => 100],
    ];

    /**
     * Money in and out by month.
     *
     * @param  array<string, array{in: Money, out: Money, net: Money}>  $rows  by month
     * @return array{title: string, desc: string, axis: list<string>, months: list<array{text: string, skip: bool}>, drawings: array<string, array<string, mixed>>}
     */
    public static function inOut(array $rows, ?string $partial, string $today): array
    {
        $max = 0;

        foreach ($rows as $row) {
            $max = max($max, $row['in']->minor(), $row['out']->minor());
        }

        [$step, $top] = self::steps(0, $max);
        $count = max(1, count($rows));
        $drawings = [];

        foreach (self::SIZES as $size => $box) {
            $width = $box['w'] * 10;
            $height = $box['h'] * 10;
            $slot = intdiv($width, $count);
            $bar = max(10, min($box['bar'], intdiv($slot - 60, 2)));
            $bars = [];
            $i = 0;

            foreach ($rows as $month => $row) {
                $start = $i * $slot + intdiv($slot - (2 * $bar + 20), 2);
                $isPartial = $month === $partial;
                $name = Month::label($month).($isPartial ? ', to '.Show::monthDay($today) : '');

                foreach (['in' => $start, 'out' => $start + $bar + 20] as $side => $x) {
                    $h = self::scale(max(0, $row[$side]->minor()), $top, $height);
                    $bars[] = [
                        'class' => 'bar-'.$side.($isPartial ? ' partial' : ''),
                        'x' => self::px($x), 'y' => self::px($height - $h), 'w' => self::px($bar), 'h' => self::px($h),
                        'title' => $name.': money '.$side.' '.$row[$side]->format(),
                    ];
                }

                $i++;
            }

            $drawings[$size] = $box + ['grid' => self::gridLines(intdiv($top, $step), $height), 'bars' => $bars];
        }

        $desc = [];

        foreach ($rows as $month => $row) {
            $desc[] = Month::label($month).($month === $partial ? ', to '.Show::monthDay($today) : '').': in '.$row['in']->format().', out '.$row['out']->format();
        }

        return [
            'title' => 'Money in and out by month',
            'desc' => implode('; ', $desc).'.',
            'axis' => self::axisLabels(0, $top, $step),
            'months' => self::monthLabels(array_keys($rows), $partial),
            'drawings' => $drawings,
        ];
    }

    /**
     * Net worth at each month end.
     *
     * @return array{title: string, desc: string, axis: list<string>, months: list<array{text: string, skip: bool}>, drawings: array<string, array<string, mixed>>}
     */
    public static function netWorth(NetWorthReport $report): array
    {
        $values = array_map(static fn (array $r): int => $r['net']->minor(), $report->rows);
        $invest = $report->hasInvestments() ? array_map(static fn (array $r): int => $r['groups']['Investments']->minor(), $report->rows) : [];
        [$step, $top, $bottomValue] = self::steps(min([0, ...$values, ...$invest]), max([0, ...$values, ...$invest]));
        $count = max(1, count($values));
        $span = $top - $bottomValue;
        $drawings = [];

        foreach (self::SIZES as $size => $box) {
            $width = $box['w'] * 10;
            $height = $box['h'] * 10;
            $slot = intdiv($width, $count);
            $y = static fn (int $v): int => $height - self::scale($v - $bottomValue, $span, $height);
            $points = [];
            $second = [];
            $dots = [];
            $i = 0;

            foreach ($report->rows as $month => $row) {
                $px = $i * $slot + intdiv($slot, 2);
                $py = $y($row['net']->minor());
                $points[] = self::px($px).','.self::px($py);

                if ($invest !== []) {
                    $second[] = self::px($px).','.self::px($y($row['groups']['Investments']->minor()));
                }

                $dots[] = ['cx' => self::px($px), 'cy' => self::px($py), 'class' => $month === $report->partial ? 'dot partial' : 'dot', 'title' => Show::shortDay($row['day']).': '.$row['net']->format()];
                $i++;
            }

            $drawings[$size] = $box + [
                'grid' => self::gridLines(intdiv($span, $step), $height),
                'zero' => self::px($y(0)),
                'points' => implode(' ', $points),
                'second' => $second === [] ? null : implode(' ', $second),
                'dots' => $dots,
            ];
        }

        $desc = array_map(static fn (array $r): string => Show::shortDay($r['day']).': '.$r['net']->format().($invest === [] ? '' : ', the investment accounts '.$r['groups']['Investments']->format()), $report->rows);

        return [
            'title' => 'Net worth at each month end',
            'desc' => implode('; ', $desc).'.',
            'axis' => self::axisLabels($bottomValue, $top, $step),
            'months' => self::monthLabels(array_keys($report->rows), $report->partial),
            'drawings' => $drawings,
        ];
    }

    /**
     * The axis's amounts, from the top step down.
     *
     * @return list<string>
     */
    public static function axisLabels(int $bottom, int $top, int $step): array
    {
        $labels = [];

        for ($v = $top; $v >= $bottom; $v -= $step) {
            $labels[] = self::axis($v, $step);
        }

        return $labels;
    }

    /**
     * Each month's label ("Oct*" for the one not over); on a phone, with more
     * than six months, every other one is left blank, counting back from the last.
     *
     * @param  list<string>  $months
     * @return list<array{text: string, skip: bool}>
     */
    private static function monthLabels(array $months, ?string $partial): array
    {
        $count = count($months);
        $labels = [];

        foreach ($months as $i => $month) {
            $labels[] = ['text' => Month::first($month)->format('M').($month === $partial ? '*' : ''), 'skip' => $count > 6 && ($count - 1 - $i) % 2 === 1];
        }

        return $labels;
    }

    /**
     * The y of each step's grid line, from the top (0) to the bottom, evenly spaced.
     *
     * @return list<string>
     */
    public static function gridLines(int $steps, int $height): array
    {
        $lines = [];

        for ($i = 0; $i <= $steps; $i++) {
            $lines[] = self::px(intdiv($i * $height, max(1, $steps)));
        }

        return $lines;
    }

    /**
     * Small multiples: for each group, one bar a month on the group's own
     * scale, in a 360 by 44 box.
     *
     * @return list<array{name: string, total: Money, bars: list<array<string, string>>}>
     */
    public static function multiples(SpendingReport $report, string $today): array
    {
        $rows = [];
        $count = max(1, count($report->months));
        $slot = intdiv(3600, $count);
        $bar = intdiv($slot * 8, 10);

        foreach ($report->groups as $group) {
            $max = 0;

            foreach ($group['cells'] as $amount) {
                $max = max($max, $amount->minor());
            }

            $bars = [];
            $i = 0;

            foreach ($group['cells'] as $month => $amount) {
                $h = $max === 0 ? 0 : self::scale(max(0, $amount->minor()), $max, 400);
                $bars[] = [
                    'class' => $month === $report->partial ? 'bar-one partial' : 'bar-one',
                    'x' => self::px($i * $slot + intdiv($slot - $bar, 2)), 'y' => self::px(440 - $h), 'w' => self::px($bar), 'h' => self::px($h),
                    'title' => $group['name'].', '.Month::label($month).($month === $report->partial ? ', to '.Show::monthDay($today) : '').': '.$amount->format(),
                ];
                $i++;
            }

            $rows[] = ['name' => $group['name'], 'total' => $group['total'], 'bars' => $bars];
        }

        return $rows;
    }

    /**
     * A round step for the axis and the values it covers: at most about five
     * steps from the lowest to the highest value, zero always on a step.
     *
     * @return array{0: int, 1: int, 2: int} the step, the top and the bottom, in cents
     */
    public static function steps(int $low, int $high): array
    {
        $unit = 10 ** Currency::current()->digits;
        $spread = max($high - $low, $unit);
        $step = $unit;

        for ($power = $unit; ; $power *= 10) {
            foreach ([1, 2, 5] as $m) {
                $step = $m * $power;

                if ($spread <= 5 * $step) {
                    break 2;
                }
            }
        }

        // Whole steps up from zero to the highest value, and down to the lowest.
        $top = max($step, intdiv(max(0, $high) + $step - 1, $step) * $step);
        $bottom = $low < 0 ? -intdiv(-$low + $step - 1, $step) * $step : 0;

        return [$step, $top, $bottom];
    }

    /** "$2k", "−$5k", "$500": an axis label, in the install's currency. */
    public static function axis(int $minor, int $step): string
    {
        $unit = 10 ** Currency::current()->digits;
        $major = intdiv(abs($minor), $unit);
        $sign = $minor < 0 ? "\u{2212}" : '';
        $symbol = Currency::current()->symbol;

        if ($step >= 1000 * $unit) {
            return $sign.$symbol.number_format(intdiv($major, 1000)).'k';
        }

        return $sign.$symbol.number_format($major);
    }

    /** A value's length on an axis, in tenths of a pixel, rounded half up. */
    public static function scale(int $value, int $max, int $length): int
    {
        if ($max <= 0) {
            return 0;
        }

        return intdiv(2 * $value * $length + $max, 2 * $max);
    }

    /** Tenths of a pixel as SVG writes them: 1234 is "123.4". */
    public static function px(int $tenths): string
    {
        $sign = $tenths < 0 ? '-' : '';
        $tenths = abs($tenths);

        return $sign.intdiv($tenths, 10).($tenths % 10 === 0 ? '' : '.'.($tenths % 10));
    }
}

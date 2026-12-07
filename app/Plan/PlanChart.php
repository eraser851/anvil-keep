<?php

namespace App\Plan;

use App\Money\Money;
use App\Reports\Chart;

/**
 * Plan's line charts (Keep 0.4, plan decision X17), worked out on the server
 * for inline SVG as 0.3's reports are (App\Reports\Chart): no chart library
 * and no script. A goal's saved amount at each month end with its target, and
 * cash flow's end-of-day balances with the cushion and the lowest day.
 *
 * - The drawing holds shapes only; its words (the axis's amounts and the
 *   dates) are text beside and under it (resources/views/reports/chart-plot).
 * - The line you set (a target, a cushion, or zero) is dashed, not only
 *   colored, and named in the legend with its amount; the lowest day has a
 *   ring.
 * - The drawing's title is the finding in one sentence, the same sentence is
 *   visible above it, and every plotted value is in a table one link away.
 *
 * Places are whole tenths of a pixel worked from whole cents with integer
 * math, so no floating-point number touches an amount.
 */
final class PlanChart
{
    private const SIZES = [
        'wide' => ['w' => 700, 'h' => 220],
        'narrow' => ['w' => 300, 'h' => 200],
    ];

    /**
     * @param  list<array{label: string, value: Money, title: string}>  $points  in order; label under the point ('' for none)
     * @param  Money|null  $line  the dashed line: a target or a cushion
     * @param  int|null  $low  the index of the point to ring (the lowest day)
     * @param  array{0: string, 1: string}  $ends  the words under the first and the last point
     * @param  list<Money>|null  $second  a second series at the same points, drawn dotted (the debt planner's
     *                                    "minimums only" beside the plan chosen); missing points are $0.00
     * @return array{title: string, desc: string, axis: list<string>, months: list<array{text: string, skip: bool}>, ends: array{0: string, 1: string}, drawings: array<string, array<string, mixed>>}
     */
    public static function line(array $points, ?Money $line, ?int $low, string $title, string $desc, array $ends, ?array $second = null): array
    {
        $values = array_map(static fn (array $p): int => $p['value']->minor(), $points);

        if ($line !== null) {
            $values[] = $line->minor();
        }

        foreach ($second ?? [] as $v) {
            $values[] = $v->minor();
        }

        [$step, $top, $bottom] = Chart::steps(min([0, ...$values]), max([0, ...$values]));
        $count = max(1, count($points));
        $span = $top - $bottom;
        $drawings = [];

        foreach (self::SIZES as $size => $box) {
            $width = $box['w'] * 10;
            $height = $box['h'] * 10;
            $slot = intdiv($width, $count);
            $y = static fn (int $v): int => $height - Chart::scale($v - $bottom, $span, $height);
            $coords = [];
            $dots = [];

            foreach ($points as $i => $point) {
                $px = $i * $slot + intdiv($slot, 2);
                $py = $y($point['value']->minor());
                $coords[] = Chart::px($px).','.Chart::px($py);

                if ($count <= 24) {
                    $dots[] = ['cx' => Chart::px($px), 'cy' => Chart::px($py), 'title' => $point['title']];
                }
            }

            $others = null;

            if ($second !== null) {
                $others = [];

                foreach (array_keys($points) as $i) {
                    $others[] = Chart::px($i * $slot + intdiv($slot, 2)).','.Chart::px($y(($second[$i] ?? Money::zero())->minor()));
                }

                $others = implode(' ', $others);
            }

            $ring = null;

            if ($low !== null && isset($points[$low])) {
                $ring = ['cx' => Chart::px($low * $slot + intdiv($slot, 2)), 'cy' => Chart::px($y($points[$low]['value']->minor())), 'title' => $points[$low]['title']];
            }

            $drawings[$size] = $box + [
                'grid' => Chart::gridLines(intdiv($span, $step), $height),
                'zero' => Chart::px($y(0)),
                'line' => $line === null ? null : Chart::px($y($line->minor())),
                'points' => implode(' ', $coords),
                'second' => $others,
                'dots' => $dots,
                'ring' => $ring,
            ];
        }

        return [
            'title' => $title,
            'desc' => $desc,
            'axis' => Chart::axisLabels($bottom, $top, $step),
            'months' => array_map(static fn (array $p): array => ['text' => $p['label'], 'skip' => false], $points),
            'ends' => $ends,
            'drawings' => $drawings,
        ];
    }
}

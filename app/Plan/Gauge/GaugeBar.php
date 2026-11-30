<?php

namespace App\Plan\Gauge;

use App\Reports\Chart;

/**
 * The gauge's bar (Keep 0.4, X17): a horizontal bar, not a dial, from 0 to
 * at least 6 months (further when the target or the months covered are
 * further), with a tick at the target. Decorative: the number of months is
 * text beside it, "below your target" is said in words, and the months under
 * the bar and the target's label are text, not drawing (as 0.3's charts).
 *
 * The bar runs from the middle of the first month's slot to the middle of
 * the last one, so each month's number, in equal slots under the drawing,
 * sits under its place on the bar at every width.
 */
final class GaugeBar
{
    /** The two drawings: wide (560 by 40) and narrow (330 by 40). */
    public const SIZES = ['wide' => 560, 'narrow' => 330];

    /** The months the bar shows: 0 to at least 6. */
    public static function scale(GaugeFigures $gauge): int
    {
        return max(6, intdiv(max($gauge->tenths ?? 0, $gauge->targetTenths ?? 0) + 9, 10));
    }

    /**
     * @return array<string, array{w: int, x: string, track: string, fill: string, target: string|null}>
     */
    public static function drawings(GaugeFigures $gauge): array
    {
        $scale = self::scale($gauge);
        $covered = $gauge->tenths ?? 0;
        $out = [];

        foreach (self::SIZES as $size => $width) {
            $slot = intdiv($width * 10, $scale + 1);
            $x = intdiv($slot, 2);
            $track = $slot * $scale;
            $at = static fn (int $tenths): int => $x + intdiv($track * min($tenths, $scale * 10), $scale * 10);

            $out[$size] = [
                'w' => $width,
                'x' => Chart::px($x),
                'track' => Chart::px($track),
                'fill' => Chart::px($at($covered) - $x),
                'target' => $gauge->targetTenths === null ? null : Chart::px($at($gauge->targetTenths)),
            ];
        }

        return $out;
    }
}

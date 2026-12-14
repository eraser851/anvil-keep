<?php

namespace App\Invest\PriceFiles;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * A number from a cell of a price or positions file, exact (never through a
 * floating-point number): "$1,234.56", "1.234,56" with a decimal comma,
 * "(12.50)" or "-12.50" for a minus, spaces and a currency sign left out. A
 * cell that isn't a number gives the reason instead.
 */
final class Numbers
{
    /**
     * @return array{0: BigDecimal|null, 1: string|null} the number, or null and why
     */
    public static function read(string $cell, string $decimalMark = '.'): array
    {
        $text = trim($cell);

        if ($text === '') {
            return [null, null];
        }

        $minus = false;

        if (preg_match('/^\((.*)\)$/s', $text, $m) === 1) {
            [$text, $minus] = [$m[1], true];
        }

        $text = str_replace(['US$', 'USD', "\u{2212}", "\u{00A0}", ' ', '$', '€', '£', '¥'], ['', '', '-', '', '', '', '', '', ''], $text);

        if (str_starts_with($text, '-')) {
            [$text, $minus] = [substr($text, 1), ! $minus];
        } elseif (str_starts_with($text, '+')) {
            $text = substr($text, 1);
        }

        $text = $decimalMark === ',' ? str_replace(['.', ','], ['', '.'], $text) : str_replace(',', '', $text);

        if (preg_match('/^(\d+(\.\d*)?|\.\d+)$/', $text) !== 1) {
            return [null, sprintf('"%s" is not a number.', trim($cell))];
        }

        try {
            $number = BigDecimal::of(str_starts_with($text, '.') ? '0'.$text : rtrim($text, '.'));
        } catch (MathException) {
            return [null, sprintf('"%s" is not a number.', trim($cell))];
        }

        return [$minus ? $number->negated() : $number, null];
    }

    /**
     * The decimal mark a column of numbers uses: a comma when some cell ends
     * in a comma and digits that can't be a thousands group (",5", ",12",
     * ",123456") and none ends in a point and digits; a point otherwise.
     *
     * @param  list<string>  $cells
     */
    public static function decimalMark(array $cells): string
    {
        $comma = 0;
        $point = 0;

        foreach ($cells as $cell) {
            $cell = trim($cell);
            $comma += preg_match('/,(\d{1,2}|\d{4,})\)?$/', $cell) === 1 ? 1 : 0;
            $point += preg_match('/\.\d+\)?$/', $cell) === 1 && preg_match('/\.\d{3}\.\d{3}/', $cell) !== 1 ? 1 : 0;
        }

        return $comma > 0 && $point === 0 ? ',' : '.';
    }

    /** Whether a cell holds a number with a digit in it. */
    public static function isNumber(string $cell): bool
    {
        return preg_match('/\d/', $cell) === 1 && self::read($cell)[0] !== null;
    }
}

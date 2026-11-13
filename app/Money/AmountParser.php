<?php

namespace App\Money;

/**
 * Reads an amount written the way banks and people write them, exactly.
 *
 * Accepted, as banks' files show them:
 * - a sign in front: "-12.50", "+12.50", or the true minus "−12.50";
 * - parentheses for money out: "(12.50)";
 * - a minus at the end: "12.50-";
 * - "CR" or "DR" after the number, as some card statements write money in
 *   and money out: "12.50 CR" is plus, "12.50 DR" is minus;
 * - a currency symbol or code: "$1,234.56", "USD 1,234.56";
 * - thousands separators, and spaces between groups;
 * - a decimal comma ("12,50") when the file uses one. Without a stated mark,
 *   a comma counts as the decimal mark only when it is the last separator
 *   and one or two digits follow it ("1.234,56", "12,5"); "1,234" is one
 *   thousand two hundred and thirty-four.
 *
 * Nothing is rounded: "12.345" in US dollars is refused, with the reason.
 * Nor is an amount of a trillion or more (Keep 0.3): a 20-digit number is a
 * typing slip, and the database keeps whole cents in a 64-bit number.
 */
final class AmountParser
{
    /** The smallest amount refused as too large: one trillion. */
    public const LIMIT = '1000000000000';

    /**
     * @param  string|null  $decimalMark  "." or ",", or null to work it out from the text
     *
     * @throws AmountException with a plain reason
     */
    public static function parse(string $text, ?string $decimalMark = null): Money
    {
        $original = trim($text);
        $value = str_replace(["\u{00A0}", "\u{202F}", "\t"], ' ', $original);
        $value = trim($value);

        if ($value === '') {
            throw new AmountException('There is no amount.');
        }

        $negative = false;
        $signs = 0;

        // Parentheses around the whole amount mean money out.
        if (preg_match('/^\((.*)\)$/', $value, $match) === 1) {
            $negative = true;
            $signs++;
            $value = trim($match[1]);
        }

        // "CR" and "DR" after the number.
        if (preg_match('/^(.*?[0-9.,)])\s*(CR|DR)\.?$/i', $value, $match) === 1) {
            $negative = strtoupper($match[2]) === 'DR' ? ! $negative : $negative;
            $signs++;
            $value = trim($match[1]);
        }

        // A sign at the start (before or after a currency symbol) or at the end.
        $minus = '(?:-|\x{2212}|\x{2013})';
        if (preg_match('/^'.$minus.'\s*(.*)$/u', $value, $match) === 1) {
            $negative = ! $negative;
            $signs++;
            $value = trim($match[1]);
        } elseif (preg_match('/^\+\s*(.*)$/', $value, $match) === 1) {
            $signs++;
            $value = trim($match[1]);
        }

        // A currency symbol or code in front or behind.
        $currency = Currency::current();
        $symbols = array_unique(array_filter([trim($currency->symbol), $currency->code, 'US$', '$', '€', '£']));
        usort($symbols, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $quoted = implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $symbols));
        $value = trim((string) preg_replace('/^(?:'.$quoted.')\s*/iu', '', $value));
        $value = trim((string) preg_replace('/\s*(?:'.$quoted.')$/iu', '', $value));

        // A sign after the symbol ("$-12.50") or at the end ("12.50-").
        if (preg_match('/^'.$minus.'\s*(.*)$/u', $value, $match) === 1) {
            $negative = ! $negative;
            $signs++;
            $value = trim($match[1]);
        } elseif (preg_match('/^(.*?)\s*'.$minus.'$/u', $value, $match) === 1) {
            $negative = ! $negative;
            $signs++;
            $value = trim($match[1]);
        }

        if ($signs > 1) {
            throw new AmountException("\"{$original}\" has more than one sign, so it is not clear whether it is money in or out.");
        }

        $value = str_replace(' ', '', $value);

        if (preg_match('/^[0-9.,]*[0-9][0-9.,]*$|^[.,][0-9]+$/', $value) !== 1) {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        $number = self::withPointDecimal($value, $decimalMark, $original);

        try {
            $money = Money::of($number);
        } catch (AmountException) {
            throw new AmountException(sprintf(
                '"%s" has more than %d %s after the decimal point.',
                $original,
                $currency->digits,
                $currency->digits === 1 ? 'digit' : 'digits',
            ));
        }

        if ($money->decimal()->abs()->isGreaterThanOrEqualTo(self::LIMIT)) {
            throw new AmountException(sprintf('"%s" is too large. Keep takes amounts under %s1,000,000,000,000.', $original, trim($currency->symbol) === $currency->code ? $currency->code.' ' : $currency->symbol));
        }

        return $negative ? $money->negated() : $money;
    }

    /** Whether the text can be read as an amount. */
    public static function isAmount(string $text, ?string $decimalMark = null): bool
    {
        try {
            self::parse($text, $decimalMark);

            return true;
        } catch (AmountException) {
            return false;
        }
    }

    /** Turn the digits and separators into a plain number with a decimal point. */
    private static function withPointDecimal(string $value, ?string $decimalMark, string $original): string
    {
        $lastPoint = strrpos($value, '.');
        $lastComma = strrpos($value, ',');

        if ($decimalMark === null) {
            if ($lastPoint !== false && $lastComma !== false) {
                $decimalMark = $lastPoint > $lastComma ? '.' : ',';
            } elseif ($lastComma !== false) {
                $after = strlen($value) - $lastComma - 1;
                $decimalMark = (substr_count($value, ',') === 1 && $after >= 1 && $after <= 2) ? ',' : '.';
            } else {
                $decimalMark = '.';
            }
        }

        $thousands = $decimalMark === '.' ? ',' : '.';

        if (substr_count($value, $decimalMark) > 1) {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        [$whole, $fraction] = str_contains($value, $decimalMark)
            ? explode($decimalMark, $value, 2)
            : [$value, ''];

        if (str_contains($fraction, $thousands)) {
            throw new AmountException("\"{$original}\" is not an amount.");
        }

        // Thousands separators must sit between groups of three digits.
        if (str_contains($whole, $thousands)) {
            $groups = explode($thousands, $whole);

            foreach ($groups as $i => $group) {
                $ok = $i === 0 ? preg_match('/^\d{1,3}$/', $group) === 1 : preg_match('/^\d{3}$/', $group) === 1;

                if (! $ok) {
                    throw new AmountException("\"{$original}\" is not an amount.");
                }
            }

            $whole = implode('', $groups);
        }

        $whole = $whole === '' ? '0' : $whole;

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }
}

<?php

namespace App\Money;

use InvalidArgumentException;

/**
 * The one currency of this install (plan decision K7): its code, how many
 * digits it has after the decimal point, and the symbol shown before amounts.
 *
 * Amounts are stored as whole numbers of the smallest unit (cents for US
 * dollars), so the number of digits is what turns a stored number back into
 * an amount. A currency that is not listed below gets two digits and shows
 * its code instead of a symbol.
 */
final class Currency
{
    /** Digits after the decimal point, for currencies that do not use two. */
    private const DIGITS = [
        'BHD' => 3, 'CLP' => 0, 'IQD' => 3, 'ISK' => 0, 'JOD' => 3, 'JPY' => 0,
        'KRW' => 0, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'PYG' => 0, 'TND' => 3,
        'UGX' => 0, 'VND' => 0,
    ];

    /** Symbols shown before an amount. Other currencies show their code. */
    private const SYMBOLS = [
        'AUD' => '$', 'CAD' => '$', 'EUR' => '€', 'GBP' => '£', 'INR' => '₹',
        'JPY' => '¥', 'MXN' => '$', 'NZD' => '$', 'USD' => '$',
    ];

    private function __construct(
        public readonly string $code,
        public readonly int $digits,
        public readonly string $symbol,
    ) {}

    /** A currency by its three-letter code, for example "USD". */
    public static function of(string $code): self
    {
        $code = strtoupper(trim($code));

        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new InvalidArgumentException("\"{$code}\" is not a three-letter currency code.");
        }

        return new self($code, self::DIGITS[$code] ?? 2, self::SYMBOLS[$code] ?? $code.' ');
    }

    /** The install's currency, from config/keep.php. */
    public static function current(): self
    {
        return self::of((string) config('keep.currency', 'USD'));
    }
}

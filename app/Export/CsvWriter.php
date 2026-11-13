<?php

namespace App\Export;

/**
 * Writes CSV the way every spreadsheet reads it (Keep 0.3, plan decision W7;
 * mockup question WM14): UTF-8 with a byte-order mark, so "›" and accented
 * names read right; CRLF line ends; RFC 4180 quoting, a cell quoted when it
 * holds a comma, a quote, a line break, or a space at either end.
 *
 * Formula-safe: a text cell beginning with =, +, -, @, a tab or a carriage
 * return is written with an apostrophe in front, so a spreadsheet shows it
 * as text and never runs it. Dates, amounts and ids are not text cells: an
 * amount's minus stays a number.
 */
final class CsvWriter
{
    public const BOM = "\xEF\xBB\xBF";

    /** @var list<string> */
    private array $lines = [];

    /** @param list<string> $header */
    public function __construct(array $header)
    {
        $this->lines[] = implode(',', array_map(self::text(...), $header));
    }

    /**
     * Add a row: each cell a string (text, made formula-safe), or a
     * Plain cell for a date, an amount or an id (written as it is).
     *
     * @param  list<string|Plain|null>  $cells
     */
    public function row(array $cells): void
    {
        $this->lines[] = implode(',', array_map(static fn (string|Plain|null $c): string => $c instanceof Plain ? self::quote($c->value) : self::text($c), $cells));
    }

    public function count(): int
    {
        return count($this->lines) - 1;
    }

    public function contents(): string
    {
        return self::BOM.implode("\r\n", $this->lines)."\r\n";
    }

    /** A text cell, formula-safe and quoted when it must be. */
    public static function text(?string $value): string
    {
        $value ??= '';

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'".$value;
        }

        return self::quote($value);
    }

    private static function quote(string $value): string
    {
        return preg_match('/[",\r\n]/', $value) === 1 || ($value !== '' && ($value[0] === ' ' || str_ends_with($value, ' ')))
            ? '"'.str_replace('"', '""', $value).'"'
            : $value;
    }
}

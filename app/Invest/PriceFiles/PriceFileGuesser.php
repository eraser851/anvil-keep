<?php

namespace App\Invest\PriceFiles;

use App\Imports\Csv\CsvFile;
use App\Imports\Csv\DateFormat;
use App\Support\KeepException;

/**
 * Guesses which column of a price file or a positions file holds what, from
 * the column names when the file has them and from what the cells hold when
 * it does not; then the date format and the decimal mark. The guess is only a
 * start: the columns step shows it beside the file's first rows, with the
 * reasons, and the preview shows every row as Keep reads it.
 */
final class PriceFileGuesser
{
    private const DATE = ['date', 'price date', 'as of', 'as of date', 'close date', 'pricing date', 'day', 'time'];

    private const SYMBOL = ['symbol', 'ticker', 'ticker symbol', 'symbol/cusip', 'security', 'security symbol', 'coin', 'asset', 'currency', 'instrument'];

    private const PRICE = ['price', 'close', 'closing price', 'close price', 'last price', 'last', 'price per share', 'unit price', 'share price', 'market price', 'current price', 'nav', 'last price $', 'price ($)'];

    private const QUANTITY = ['quantity', 'qty', 'shares', 'units', 'quantity held', 'shares held', 'balance', 'holding', 'holdings', 'amount held'];

    private const VALUE = ['market value', 'value', 'current value', 'total value', 'market value ($)', 'mkt val', 'mkt value', 'mkt val (market value)', 'value ($)', 'ending value'];

    /**
     * @return array{columns: PriceFileColumns, reason: string, date_reason: string|null}
     */
    public function guess(CsvFile $file, string $kind, string $currency): array
    {
        $names = $file->columnNames();
        $hasHeader = $file->headerRow() !== null;
        $rows = $file->dataRows();

        if ($rows === []) {
            throw new KeepException($kind === PriceFileColumns::PRICES ? 'This file has no rows of prices in it.' : 'This file has no rows of positions in it.');
        }

        $column = static fn (string $name): array => array_map(static fn (array $cells): string => (string) ($cells[array_search($name, $names, true)] ?? ''), array_values($rows));
        $share = [];

        foreach ($names as $name) {
            $cells = array_values(array_filter($column($name), static fn (string $c): bool => $c !== ''));
            $count = max(1, count($cells));
            $share[$name] = [
                'date' => count(array_filter($cells, static fn (string $c): bool => DateFormat::anyReads($c))) / $count,
                'number' => count(array_filter($cells, static fn (string $c): bool => Numbers::isNumber($c))) / $count,
                'symbol' => count(array_filter($cells, static fn (string $c): bool => preg_match('/^[A-Za-z][A-Za-z0-9.\-\/]{0,19}$/', trim($c)) === 1)) / $count,
            ];
        }

        $taken = [];
        $byName = function (array $wanted) use ($names, $hasHeader, &$taken): ?string {
            if (! $hasHeader) {
                return null;
            }

            $normal = static fn (string $n): string => trim((string) preg_replace('/\s+/', ' ', mb_strtolower(str_replace(['_', '-'], ' ', $n))));

            foreach ($wanted as $want) {
                foreach ($names as $name) {
                    if ($normal($name) === $want && ! in_array($name, $taken, true)) {
                        return $taken[] = $name;
                    }
                }
            }

            return null;
        };
        $byContent = function (string $what, float $atLeast) use ($names, $share, &$taken): ?string {
            foreach ($names as $name) {
                if (! in_array($name, $taken, true) && $share[$name][$what] >= $atLeast) {
                    return $taken[] = $name;
                }
            }

            return null;
        };

        $reason = $hasHeader
            ? 'Keep guessed each column from its name. Check each one against the file\'s first rows.'
            : 'This file has no column names, so Keep guessed each column from what it holds. Check each one against the file\'s first rows.';

        if ($kind === PriceFileColumns::PRICES) {
            $date = $byName(self::DATE);
            $symbol = $byName(self::SYMBOL);
            $price = $byName(self::PRICE);
            $date ??= $byContent('date', 0.5);
            $symbol ??= $byContent('symbol', 0.5);
            $price ??= $byContent('number', 0.8);
            [$format, $dateReason] = $date === null ? [DateFormat::YearMonthDay, null] : DateFormat::guess($column($date), $currency);
            $mark = Numbers::decimalMark($price === null ? [] : $column($price));

            return ['columns' => $this->make($kind, $names, $hasHeader, $symbol, $date, $format, $price, null, null, $mark), 'reason' => $reason, 'date_reason' => $dateReason];
        }

        $symbol = $byName(self::SYMBOL);
        $quantity = $byName(self::QUANTITY);
        $price = $byName(self::PRICE);
        $value = $byName(self::VALUE);
        $symbol ??= $byContent('symbol', 0.5);
        $quantity ??= $byContent('number', 0.8);
        if ($price === null && $value === null) {
            $price = $byContent('number', 0.8);
        }
        $cells = [];
        foreach (array_filter([$quantity, $price, $value]) as $numbers) {
            $cells = array_merge($cells, $column($numbers));
        }
        $mark = Numbers::decimalMark($cells);

        return ['columns' => $this->make($kind, $names, $hasHeader, $symbol, null, DateFormat::YearMonthDay, $price, $quantity, $value, $mark), 'reason' => $reason, 'date_reason' => null];
    }

    /**
     * The guess as a mapping, or a mapping with only what fits when a column
     * could not be found (the columns step then asks for it).
     */
    private function make(string $kind, array $names, bool $hasHeader, ?string $symbol, ?string $date, DateFormat $format, ?string $price, ?string $quantity, ?string $value, string $mark): PriceFileColumns
    {
        try {
            return new PriceFileColumns($kind, $names, $hasHeader, (string) $symbol, $date, $format, $price, $quantity, $value, $mark);
        } catch (KeepException) {
            // Something is missing: the first column for each part not found, for the person to correct.
            $first = $names[0] ?? 'Column 1';
            $unused = array_values(array_diff($names, array_filter([$symbol, $date, $price, $quantity, $value])));
            $pick = static function () use (&$unused, $first): string {
                return array_shift($unused) ?? $first;
            };

            $symbol ??= $pick();

            if ($kind === PriceFileColumns::PRICES) {
                $date ??= $pick();
                $price ??= $pick();
            } else {
                $quantity ??= $pick();
                $price ??= $value === null ? $pick() : null;
            }

            try {
                return new PriceFileColumns($kind, $names, $hasHeader, $symbol, $date, $format, $price, $quantity, $value, $mark);
            } catch (KeepException) {
                throw new KeepException($kind === PriceFileColumns::PRICES
                    ? 'A price file needs at least three columns: the date, the symbol and the price.'
                    : 'A positions file needs at least two columns: the symbol, and the quantity; and the price or the value.');
            }
        }
    }
}

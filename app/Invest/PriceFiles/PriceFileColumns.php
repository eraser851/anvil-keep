<?php

namespace App\Invest\PriceFiles;

use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\DateFormat;
use App\Support\KeepException;

/**
 * Which column of a price file or a positions file holds what (Keep 0.5, plan
 * section F), chosen on the columns step and remembered, as a statement's
 * columns are: the price file's for the install, a positions file's for its
 * account (App\Invest\PriceFiles\PriceFileMappings). Columns are named by
 * the file's column names ("Column 1"... for a file without them), so a file
 * whose columns move about still fits.
 *
 * - A price file: the date, the symbol and the price, with the date format.
 * - A positions file: the symbol, the quantity, and the price or the value
 *   (or both); its day is chosen with the file, not read from it.
 *
 * A refusal names the field it is about ({@see self::$field}).
 */
final class PriceFileColumns
{
    public const PRICES = 'prices';

    public const POSITIONS = 'positions';

    /**
     * @param  list<string>  $names  the file's column names, in order
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $names,
        public readonly bool $hasHeader,
        public readonly string $symbol,
        public readonly ?string $date = null,
        public readonly DateFormat $dateFormat = DateFormat::YearMonthDay,
        public readonly ?string $price = null,
        public readonly ?string $quantity = null,
        public readonly ?string $value = null,
        public readonly string $decimalMark = '.',
    ) {
        if (! in_array($kind, [self::PRICES, self::POSITIONS], true)) {
            throw new KeepException('Choose a price file or a positions file.');
        }

        $required = $kind === self::PRICES
            ? ['date' => $date, 'symbol' => $symbol, 'price' => $price]
            : ['symbol' => $symbol, 'quantity' => $quantity];

        foreach ($required as $what => $column) {
            if ($column === null || $column === '' || ! in_array($column, $names, true)) {
                throw new PriceFileColumnsException($what, "Choose the {$what} column.");
            }
        }

        if ($kind === self::POSITIONS && $price === null && $value === null) {
            throw new PriceFileColumnsException('price', 'Choose the price column, the value column, or both.');
        }

        foreach (['price' => $price, 'value' => $value] as $what => $column) {
            if ($column !== null && ! in_array($column, $names, true)) {
                throw new PriceFileColumnsException($what, "Choose the {$what} column: \"{$column}\" is not a column of this file.");
            }
        }

        $used = array_filter([$symbol, $date, $price, $quantity, $value], static fn (?string $c): bool => $c !== null);

        if (count($used) !== count(array_unique($used))) {
            throw new PriceFileColumnsException('symbol', 'Each column can hold one thing: choose a different column for each.');
        }

        if (! in_array($decimalMark, ['.', ','], true)) {
            throw new KeepException('The decimal mark is a point or a comma.');
        }
    }

    /** The key a file's columns are recognized by: its column names, in any order. */
    public function key(): string
    {
        return CsvColumns::keyOf($this->names, $this->hasHeader);
    }

    /** The same mapping for a file with other columns, or null when it does not fit them. */
    public function forColumns(array $names, bool $hasHeader): ?self
    {
        if (CsvColumns::keyOf($names, $hasHeader) !== $this->key()) {
            return null;
        }

        $find = static function (?string $column) use ($names): ?string {
            if ($column === null) {
                return null;
            }

            foreach ($names as $name) {
                if (mb_strtolower($name) === mb_strtolower($column)) {
                    return $name;
                }
            }

            return null;
        };

        try {
            return new self($this->kind, $names, $hasHeader, (string) $find($this->symbol), $find($this->date), $this->dateFormat, $find($this->price), $find($this->quantity), $find($this->value), $this->decimalMark);
        } catch (KeepException) {
            return null;
        }
    }

    /** What a column is read as ("Date", "Symbol"...), or null when it isn't read. */
    public function roleOf(string $name): ?string
    {
        return match ($name) {
            $this->symbol => 'Symbol',
            $this->date => 'Date',
            $this->price => 'Price',
            $this->quantity => 'Quantity',
            $this->value => 'Value',
            default => null,
        };
    }

    /** @return list<string> the columns this mapping does not read */
    public function unused(): array
    {
        return array_values(array_filter($this->names, fn (string $n): bool => $this->roleOf($n) === null));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'names' => $this->names,
            'has_header' => $this->hasHeader,
            'symbol' => $this->symbol,
            'date' => $this->date,
            'date_format' => $this->dateFormat->value,
            'price' => $this->price,
            'quantity' => $this->quantity,
            'value' => $this->value,
            'decimal_mark' => $this->decimalMark,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;

        return new self(
            (string) ($data['kind'] ?? self::PRICES),
            array_values(array_map('strval', (array) ($data['names'] ?? []))),
            (bool) ($data['has_header'] ?? true),
            (string) ($data['symbol'] ?? ''),
            $text('date'),
            DateFormat::tryFrom((string) ($data['date_format'] ?? '')) ?? DateFormat::YearMonthDay,
            $text('price'),
            $text('quantity'),
            $text('value'),
            (string) ($data['decimal_mark'] ?? '.'),
        );
    }
}

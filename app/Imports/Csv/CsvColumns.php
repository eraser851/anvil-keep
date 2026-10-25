<?php

namespace App\Imports\Csv;

use App\Support\KeepException;

/**
 * Which column of a CSV file holds what, and how dates and amounts are
 * written: the mapping chosen on the column step and saved per account
 * (mockup question KM8). Columns are named by the file's column names (or
 * "Column 1", "Column 2"... for a file without them), so a file whose
 * columns move about still fits.
 */
final class CsvColumns
{
    /** Two columns: money out, and money in. */
    public const TWO = 'two';

    /** One column, where a minus sign means money out. */
    public const MINUS_OUT = 'minus-out';

    /** One column, where a minus sign means money in (cards that show purchases as plus amounts). */
    public const MINUS_IN = 'minus-in';

    /**
     * @param  list<string>  $names  the file's column names, in order
     */
    public function __construct(
        public readonly array $names,
        public readonly bool $hasHeader,
        public readonly string $date,
        public readonly DateFormat $dateFormat,
        public readonly string $payee,
        public readonly ?string $memo,
        public readonly string $amountStyle,
        public readonly ?string $amount,
        public readonly ?string $out,
        public readonly ?string $in,
        public readonly string $decimalMark = '.',
    ) {
        if (! in_array($amountStyle, [self::TWO, self::MINUS_OUT, self::MINUS_IN], true)) {
            throw new KeepException('Choose how the file shows amounts.');
        }

        foreach (['date' => $date, 'payee' => $payee] as $what => $column) {
            if (! in_array($column, $names, true)) {
                throw new KeepException("Choose the {$what} column: \"{$column}\" is not a column of this file.");
            }
        }

        $amounts = $amountStyle === self::TWO ? ['money out' => $out, 'money in' => $in] : ['amount' => $amount];

        foreach ($amounts as $what => $column) {
            if ($column === null || ! in_array($column, $names, true)) {
                throw new KeepException("Choose the {$what} column.");
            }
        }

        if ($memo !== null && ! in_array($memo, $names, true)) {
            throw new KeepException("Choose the memo column: \"{$memo}\" is not a column of this file.");
        }
    }

    /** The key a file's columns are recognized by: its column names, in any order. */
    public static function keyOf(array $names, bool $hasHeader): string
    {
        $names = $hasHeader ? array_map(static fn (string $n): string => mb_strtolower(trim($n)), $names) : ['no column names: '.count($names)];
        sort($names, SORT_STRING);

        return hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
    }

    public function key(): string
    {
        return self::keyOf($this->names, $this->hasHeader);
    }

    /** The same mapping for a file with other columns, or null when it does not fit them. */
    public function forColumns(array $names, bool $hasHeader): ?self
    {
        if (self::keyOf($names, $hasHeader) !== $this->key()) {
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

        return new self($names, $hasHeader, (string) $find($this->date), $this->dateFormat, (string) $find($this->payee), $find($this->memo), $this->amountStyle, $find($this->amount), $find($this->out), $find($this->in), $this->decimalMark);
    }

    /** The columns this mapping does not read. */
    public function unused(): array
    {
        $used = [$this->date, $this->payee, $this->memo, $this->amount, $this->out, $this->in];

        return array_values(array_filter($this->names, static fn (string $n): bool => ! in_array($n, $used, true)));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'names' => $this->names,
            'has_header' => $this->hasHeader,
            'date' => $this->date,
            'date_format' => $this->dateFormat->value,
            'payee' => $this->payee,
            'memo' => $this->memo,
            'amount_style' => $this->amountStyle,
            'amount' => $this->amount,
            'out' => $this->out,
            'in' => $this->in,
            'decimal_mark' => $this->decimalMark,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            array_values(array_map('strval', $data['names'] ?? [])),
            (bool) ($data['has_header'] ?? true),
            (string) ($data['date'] ?? ''),
            DateFormat::from((string) ($data['date_format'] ?? DateFormat::MonthDayYear->value)),
            (string) ($data['payee'] ?? ''),
            isset($data['memo']) ? (string) $data['memo'] : null,
            (string) ($data['amount_style'] ?? self::MINUS_OUT),
            isset($data['amount']) ? (string) $data['amount'] : null,
            isset($data['out']) ? (string) $data['out'] : null,
            isset($data['in']) ? (string) $data['in'] : null,
            (string) ($data['decimal_mark'] ?? '.'),
        );
    }
}

<?php

namespace App\Imports\Csv;

use App\Money\AmountParser;

/**
 * A CSV file split into records and cells, before any column is given a
 * meaning.
 */
final class CsvFile
{
    /**
     * @param  array<int, list<string>>  $records  by row number (the first row is 1); a blank row is an empty list
     * @param  string  $delimiter  ",", ";", "\t" or "|"
     * @param  list<string>  $notes  quirks Keep handled, in plain words
     */
    public function __construct(
        public readonly array $records,
        public readonly string $delimiter,
        public readonly string $delimiterReason,
        public readonly string $encoding,
        public readonly array $notes = [],
    ) {}

    /** "commas", "semicolons", "tabs" or "vertical bars". */
    public function delimiterName(): string
    {
        return match ($this->delimiter) {
            ';' => 'semicolons',
            "\t" => 'tabs',
            '|' => 'vertical bars',
            default => 'commas',
        };
    }

    /**
     * The rows that hold something, by row number.
     *
     * @return array<int, list<string>>
     */
    public function nonBlank(): array
    {
        return array_filter($this->records, static fn (array $cells): bool => implode('', $cells) !== '');
    }

    /**
     * The row that holds the column names, or null when the file has none.
     * Rows above it are a preamble (account details some banks print first).
     */
    public function headerRow(): ?int
    {
        foreach ($this->nonBlank() as $number => $cells) {
            if (count(self::trimmed($cells)) < max(2, $this->width() - 1)) {
                continue;
            }

            return self::looksLikeData($cells) ? null : $number;
        }

        return null;
    }

    /** The first row of data: the row after the column names, or the first wide row. */
    public function firstDataRow(): ?int
    {
        $header = $this->headerRow();

        foreach ($this->nonBlank() as $number => $cells) {
            if ($header !== null ? $number > $header : count(self::trimmed($cells)) >= max(2, $this->width() - 1)) {
                return $number;
            }
        }

        return null;
    }

    /**
     * The column names: the header's cells, or "Column 1", "Column 2"... when
     * there is no header. Empty names become "Column N"; a repeated name gets
     * "(2)" after it.
     *
     * @return list<string>
     */
    public function columnNames(): array
    {
        $header = $this->headerRow();
        $cells = $header === null ? [] : self::trimmed($this->records[$header]);
        $count = max(count($cells), $this->width());
        $names = [];
        $seen = [];

        for ($i = 0; $i < $count; $i++) {
            $name = trim((string) ($cells[$i] ?? ''));
            $name = $name === '' ? 'Column '.($i + 1) : $name;
            $key = mb_strtolower($name);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $names[] = $seen[$key] > 1 ? "{$name} ({$seen[$key]})" : $name;
        }

        return $names;
    }

    /** How many rows above the column names (or above the data) hold something else. */
    public function preambleRows(): int
    {
        $first = $this->headerRow() ?? $this->firstDataRow();

        if ($first === null) {
            return 0;
        }

        return count(array_filter(array_keys($this->nonBlank()), static fn (int $n): bool => $n < $first));
    }

    /**
     * The data rows (after the column names), by row number, blank rows left out.
     *
     * @return array<int, list<string>>
     */
    public function dataRows(): array
    {
        $first = $this->firstDataRow();

        if ($first === null) {
            return [];
        }

        return array_filter($this->nonBlank(), static fn (int $n): bool => $n >= $first, ARRAY_FILTER_USE_KEY);
    }

    /** The most common number of cells in a row, ignoring empty cells at the end. */
    public function width(): int
    {
        $counts = [];

        foreach ($this->nonBlank() as $cells) {
            $width = count(self::trimmed($cells));
            $counts[$width] = ($counts[$width] ?? 0) + 1;
        }

        if ($counts === []) {
            return 0;
        }

        arsort($counts);

        return (int) array_key_first($counts);
    }

    /**
     * The cells without empty ones at the end.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    public static function trimmed(array $cells): array
    {
        while ($cells !== [] && $cells[count($cells) - 1] === '') {
            array_pop($cells);
        }

        return $cells;
    }

    /**
     * Whether a row looks like a transaction rather than column names: it has
     * a date and an amount in it.
     *
     * @param  list<string>  $cells
     */
    private static function looksLikeData(array $cells): bool
    {
        $dates = 0;
        $amounts = 0;

        foreach ($cells as $cell) {
            if ($cell === '') {
                continue;
            }

            if (DateFormat::anyReads($cell)) {
                $dates++;
            } elseif (preg_match('/\d/', $cell) === 1 && AmountParser::isAmount($cell)) {
                $amounts++;
            }
        }

        return $dates > 0 && $amounts > 0;
    }
}

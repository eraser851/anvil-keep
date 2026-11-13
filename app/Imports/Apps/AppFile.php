<?php

namespace App\Imports\Apps;

use App\Imports\StatementRow;

/**
 * A file from another app, read (Keep 0.3, plan decision W10): its rows (each
 * with its App\Imports\AppRow), the accounts it names, what the preset sets,
 * and what Keep noticed.
 */
final class AppFile
{
    /**
     * @param  string  $source  AppSource::*
     * @param  string  $label  "YNAB register export", "Mint transactions export", "QIF, type Bank"
     * @param  string  $version  stored as the import's format version: YNAB, Mint, Monarch, Keep or QIF
     * @param  list<StatementRow>  $rows
     * @param  list<string>  $accounts  the accounts the file names, in the order they first appear
     * @param  array<string, string>  $columns  what the preset sets: Keep's field => the file's column(s)
     * @param  list<string>  $notes
     * @param  string|null  $dateNote  how the dates were read (QIF)
     */
    public function __construct(
        public readonly string $source,
        public readonly string $label,
        public readonly string $version,
        public readonly array $rows,
        public readonly array $accounts,
        public readonly array $columns,
        public readonly array $notes = [],
        public readonly ?string $dateNote = null,
    ) {}

    /**
     * Every category the file names, in the order they first appear.
     *
     * @return list<string>
     */
    public function categories(): array
    {
        $seen = [];

        foreach ($this->rows as $row) {
            foreach ($row->app?->categories() ?? [] as $category) {
                $seen[$category] = true;
            }
        }

        return array_keys($seen);
    }

    /** How many rows the file marks as transfers. */
    public function transfers(): int
    {
        return count(array_filter($this->rows, static fn (StatementRow $r): bool => $r->app?->transferTo !== null));
    }

    /** How many rows are split into lines. */
    public function splits(): int
    {
        return count(array_filter($this->rows, static fn (StatementRow $r): bool => $r->app?->lines !== null));
    }
}

<?php

namespace App\Imports;

use App\Imports\Apps\AppFile;
use App\Imports\Csv\CsvColumns;
use App\Models\Import;

/**
 * Everything the review before importing shows (plan decision K6: nothing is
 * imported without a preview): the file, each account's rows sorted into
 * new, possible duplicates, already in Keep, before the opening date and
 * couldn't be read, and anything that must be settled first.
 */
final class ImportPreview
{
    /** The saved columns fit the file, so the column step is skipped (KM8). */
    public const COLUMNS_SAVED = 'saved';

    /** Columns are saved, but this file's column names differ (KM8). */
    public const COLUMNS_CHANGED = 'changed';

    /** No columns are saved for the account yet. */
    public const COLUMNS_NEW = 'new';

    /** The columns were chosen on the column step for this import. */
    public const COLUMNS_CHOSEN = 'chosen';

    /**
     * @param  string  $format  csv, ofx, qfx or qif
     * @param  list<StatementPreview>  $statements
     * @param  list<string>  $problems  what must be settled before importing
     * @param  list<string>  $notes  what Keep noticed and handled, in plain words
     */
    public function __construct(
        public readonly string $fileName,
        public readonly string $fileHash,
        public readonly int $fileSize,
        public readonly string $format,
        public readonly ?string $formatVersion,
        public readonly ?string $formatLabel,
        public readonly ?string $institution,
        public readonly array $statements,
        public readonly array $problems,
        public readonly array $notes,
        public readonly ?Import $importedBefore = null,
        public readonly ?CsvColumns $columns = null,
        public readonly ?string $columnsStatus = null,
        public readonly ?string $columnsNote = null,
        public readonly ?string $dateReason = null,
        public readonly ?string $amountReason = null,
        public readonly ?string $encoding = null,
        public readonly ?AppFile $app = null,
    ) {}

    /** Whether the file comes from another app (Keep 0.3, W10): its categories are matched before the review. */
    public function isFromApp(): bool
    {
        return $this->app !== null;
    }

    public function canImport(): bool
    {
        return $this->problems === [];
    }

    /** Whether the column step must be shown: no saved columns, or they no longer fit (KM8). */
    public function needsColumnStep(): bool
    {
        return in_array($this->columnsStatus, [self::COLUMNS_NEW, self::COLUMNS_CHANGED], true);
    }

    /** Rows in the file, across every account. */
    public function rowCount(): int
    {
        return array_sum(array_map(static fn (StatementPreview $s): int => count($s->rows), $this->statements));
    }

    public function count(string ...$statuses): int
    {
        return array_sum(array_map(static fn (StatementPreview $s): int => $s->count(...$statuses), $this->statements));
    }
}

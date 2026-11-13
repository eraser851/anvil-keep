<?php

namespace App\Imports;

use App\Imports\Csv\CsvColumns;

/**
 * What a person asks for when importing a file: the file, and the choices
 * made on the way (the account, the columns, the accounts of an OFX file, the
 * possible duplicates to keep). A preview and the import itself take the same
 * request, so what is imported is what was previewed.
 */
final class ImportRequest
{
    /**
     * @param  int|null  $accountId  the account for a CSV file; for an OFX file with one account, an override
     * @param  CsvColumns|null  $columns  the columns chosen on the column step; otherwise the saved ones, or Keep's guess
     * @param  bool  $rememberColumns  save the columns for the account (on by default, as the mockups tick it)
     * @param  array<int, int|string>  $accounts  for an OFX file: by statement position, an account id, "new" or "skip"
     * @param  array<int, bool>  $rememberIds  for an OFX file: by statement position, whether to remember the bank ids (on by default)
     * @param  array<int, array{name?: string, kind?: string}>  $newAccounts  for "new": the name and kind to use instead of Keep's suggestion
     * @param  list<int>  $keep  the rows (by row number) of possible duplicates to keep after all
     * @param  array<int, int>  $links  suggested transfers you ticked (plan decision V7): by row number, the transaction in another account to link with
     * @param  array<int, int>  $matches  "Looks like one you typed" ticked (Keep 0.3, W4): by row number, the transaction typed by hand it is
     * @param  string|null  $pendingToken  the waiting file's name, which the import claims so it is imported once (Keep 0.3)
     * @param  string|null  $source  where the file comes from (Apps\AppSource): null or "bank" for a bank's file; QIF and Keep's own export are also recognized by what they hold
     * @param  array<string, int|null>  $categoryMap  for a file from another app: its category => the Keep category chosen (W10)
     * @param  bool  $dayFirst  for a QIF file: dates are written day first
     * @param  string|null  $fileAccount  for a file from another app that names several accounts: the one to import
     * @param  array<int, int>  $transfers  rows the other app marks as transfers, ticked: by row, the account to mark them with (WM20)
     */
    public function __construct(
        public readonly string $fileName,
        public readonly string $bytes,
        public readonly ?int $accountId = null,
        public readonly ?CsvColumns $columns = null,
        public readonly bool $rememberColumns = true,
        public readonly array $accounts = [],
        public readonly array $rememberIds = [],
        public readonly array $newAccounts = [],
        public readonly array $keep = [],
        public readonly array $links = [],
        public readonly array $matches = [],
        public readonly ?string $pendingToken = null,
        public readonly ?string $source = null,
        public readonly array $categoryMap = [],
        public readonly bool $dayFirst = false,
        public readonly ?string $fileAccount = null,
        public readonly array $transfers = [],
    ) {}

    public static function fromFile(string $path, ?int $accountId = null): self
    {
        $bytes = file_get_contents($path);

        if ($bytes === false) {
            throw new ImportFileException('The file could not be read.');
        }

        return new self(basename($path), $bytes, $accountId);
    }

    /**
     * The same request with other choices.
     *
     * @param  array<string, mixed>  $changes
     */
    public function with(array $changes): self
    {
        $values = get_object_vars($this);

        foreach ($changes as $name => $value) {
            $values[$name] = $value;
        }

        return new self(...$values);
    }
}

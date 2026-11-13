<?php

namespace App\Imports;

use App\Money\Money;

/**
 * One transaction as a statement file gives it, read by the OFX or the CSV
 * reader, before Keep decides what to do with it.
 *
 * A row that could not be read has a problem (the reason, in plain words) and
 * may lack a date or an amount; it is shown as "couldn't be read" and never
 * imported.
 */
final class StatementRow
{
    /**
     * @param  int  $line  the row of the file: a CSV record number (the column names are row 1),
     *                     or the position of an OFX transaction in the file, from 1
     * @param  string|null  $date  the day, YYYY-MM-DD
     * @param  string|null  $bankText  the bank's description, kept as it is (mockup question KM19)
     * @param  string|null  $fitid  the bank's id for the transaction (OFX FITID)
     * @param  string  $raw  the row as the file has it, for "what the file says"
     * @param  int|null  $repeatOf  for an OFX row whose bank id and details repeat an earlier row of the same file: that row's line
     * @param  AppRow|null  $app  for a file from another app (Keep 0.3, W10): its payee, category, split lines and transfer
     */
    public function __construct(
        public readonly int $line,
        public readonly ?string $date,
        public readonly ?Money $amount,
        public readonly ?string $bankText,
        public readonly ?string $memo,
        public readonly ?string $fitid,
        public readonly string $raw,
        public readonly ?string $problem = null,
        public readonly ?int $repeatOf = null,
        public readonly ?AppRow $app = null,
    ) {}

    public function isReadable(): bool
    {
        return $this->problem === null;
    }

    /** The same row with its amount's sign turned round. */
    public function reversed(): self
    {
        return new self($this->line, $this->date, $this->amount?->negated(), $this->bankText, $this->memo, $this->fitid, $this->raw, $this->problem, $this->repeatOf, $this->app);
    }

    /** The same row with another bank id. */
    public function withFitid(?string $fitid): self
    {
        return new self($this->line, $this->date, $this->amount, $this->bankText, $this->memo, $fitid, $this->raw, $this->problem, $this->repeatOf, $this->app);
    }

    /** The same row, marked as repeating an earlier row of the file. */
    public function repeating(int $line): self
    {
        return new self($this->line, $this->date, $this->amount, $this->bankText, $this->memo, $this->fitid, $this->raw, $this->problem, $line, $this->app);
    }

    /** The bank's text as duplicates are compared: upper case, spaces collapsed. */
    public static function comparable(?string $text): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
    }
}

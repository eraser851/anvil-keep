<?php

namespace App\Imports;

use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Money\Money;

/**
 * One row of a file in the review before importing: what it says, and what
 * will happen to it.
 */
final class PreviewRow
{
    /**
     * @param  string  $status  a RowStatus
     * @param  string|null  $reason  why it can't be read, or why it is a possible duplicate
     * @param  string|null  $duplicateOf  transaction, deletion or row
     * @param  Transaction|null  $typed  a transaction typed by hand that looks like this row (Keep 0.3, W4): offered, not ticked
     */
    public function __construct(
        public readonly StatementRow $row,
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly ?string $duplicateOf = null,
        public readonly ?Transaction $duplicate = null,
        public readonly ?RememberedDeletion $deletion = null,
        public readonly ?int $duplicateLine = null,
        public readonly ?Transaction $typed = null,
    ) {}

    public function line(): int
    {
        return $this->row->line;
    }

    public function amount(): ?Money
    {
        return $this->row->amount;
    }

    public function adds(): bool
    {
        return RowStatus::adds($this->status);
    }
}

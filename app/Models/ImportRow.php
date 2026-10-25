<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What happened to one row of an imported file (see App\Imports\RowStatus).
 *
 * @property int $id
 * @property int $import_id
 * @property int|null $import_statement_id
 * @property int $line
 * @property string $status
 * @property int|null $account_id
 * @property CarbonImmutable|null $date
 * @property int|null $amount_minor
 * @property string|null $bank_text
 * @property string|null $memo
 * @property string|null $fitid
 * @property string|null $raw
 * @property string|null $reason
 * @property string|null $duplicate_of
 * @property int|null $duplicate_transaction_id
 * @property int|null $duplicate_deletion_id
 * @property int|null $duplicate_line
 * @property int|null $transaction_id
 */
#[Unguarded]
class ImportRow extends Model
{
    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'date' => DateOnly::class,
            'amount_minor' => 'integer',
            'duplicate_transaction_id' => 'integer',
            'duplicate_deletion_id' => 'integer',
            'duplicate_line' => 'integer',
            'transaction_id' => 'integer',
        ];
    }

    public function amount(): ?Money
    {
        return $this->amount_minor === null ? null : Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<Import, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}

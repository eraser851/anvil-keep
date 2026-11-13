<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account's part of an import: a CSV file has one, an OFX or QFX file one
 * per account it holds.
 *
 * @property int $id
 * @property int $import_id
 * @property int $position
 * @property int|null $account_id
 * @property string $matched_by
 * @property string|null $account_key
 * @property string|null $institution_id
 * @property string|null $last_four
 * @property string|null $statement_kind
 * @property string|null $account_type
 * @property CarbonImmutable|null $start_date
 * @property CarbonImmutable|null $end_date
 * @property int|null $ledger_balance_minor
 * @property CarbonImmutable|null $ledger_date
 */
#[Unguarded]
class ImportStatement extends Model
{
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'start_date' => DateOnly::class,
            'end_date' => DateOnly::class,
            'ledger_balance_minor' => 'integer',
            'ledger_date' => DateOnly::class,
        ];
    }

    public function ledgerBalance(): ?Money
    {
        return $this->ledger_balance_minor === null ? null : Money::ofMinor($this->ledger_balance_minor);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Import, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }
}

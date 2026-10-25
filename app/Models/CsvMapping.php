<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The CSV columns saved for one account (mockup question KM8): the file's
 * column names, and which one holds the date, payee, amount and memo.
 *
 * @property int $id
 * @property int $account_id
 * @property string $columns_key
 * @property string $columns
 * @property string $mapping
 * @property CarbonImmutable $updated_at
 */
#[Unguarded]
class CsvMapping extends Model
{
    protected function casts(): array
    {
        return ['updated_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}

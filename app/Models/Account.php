<?php

namespace App\Models;

use App\Accounts\AccountKind;
use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An account you keep track of: checking, savings, a card, cash, a loan or
 * anything else. Its balance is the opening balance plus every transaction
 * after the opening date (see App\Balances\Balances).
 *
 * @property int $id
 * @property string $name
 * @property AccountKind $kind
 * @property int $opening_balance_minor
 * @property CarbonImmutable $opening_date
 * @property string|null $institution
 * @property string|null $last_four
 * @property CarbonImmutable|null $archived_at
 */
#[Unguarded]
class Account extends Model
{
    protected function casts(): array
    {
        return [
            'kind' => AccountKind::class,
            'opening_balance_minor' => 'integer',
            'opening_date' => DateOnly::class,
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function openingBalance(): Money
    {
        return Money::ofMinor($this->opening_balance_minor);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** @return HasMany<AccountOfxId, $this> */
    public function ofxIds(): HasMany
    {
        return $this->hasMany(AccountOfxId::class);
    }

    /** @return HasOne<CsvMapping, $this> */
    public function csvMapping(): HasOne
    {
        return $this->hasOne(CsvMapping::class);
    }

    /**
     * Accounts that are not archived.
     *
     * @param  Builder<Account>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }
}

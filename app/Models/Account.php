<?php

namespace App\Models;

use App\Accounts\AccountKind;
use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property CarbonImmutable|null $closed_on the day an archived account closed (Keep 0.3, W3)
 * @property bool|null $in_cash_flow in cash flow or not; null is by its kind (Keep 0.4, X5)
 * @property int $cushion_minor the low-balance warning's line (Keep 0.4, X8)
 * @property bool|null $low_balance_warning the warning on or off; null is by its kind (Keep 0.4)
 * @property int|null $owner_user_id whose it is: null is Shared, otherwise one person's (Keep 0.7, H6)
 * @property bool $tax_advantaged an investment account whose sales are left out of the gains summary (Keep 0.5, Y2)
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
            'closed_on' => DateOnly::class,
            'in_cash_flow' => 'boolean',
            'cushion_minor' => 'integer',
            'low_balance_warning' => 'boolean',
            'tax_advantaged' => 'boolean',
            'owner_user_id' => 'integer',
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

    /**
     * The first day an archived account no longer counts in the totals: the
     * day it closed, or for one archived with nothing in it, the day it was
     * archived. Null while it is open (Keep 0.3, plan decision W3).
     */
    public function closedFrom(): ?string
    {
        if ($this->archived_at === null) {
            return null;
        }

        return $this->closed_on?->format('Y-m-d') ?? $this->archived_at->format('Y-m-d');
    }

    /**
     * Whether the account counts in the totals of a day: it is open, or it
     * was archived and had not closed yet on that day.
     */
    public function countsOn(string $day): bool
    {
        $closed = $this->closedFrom();

        return $closed === null || $day < $closed;
    }

    /** @return BelongsTo<User, $this> the person whose account it is; none is Shared */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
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

<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One account's statement, checked against Keep to the cent (Keep 0.3, plan
 * decision W6): its end date and closing balance, the transactions ticked
 * on it, open while you tick and finished at a difference of exactly zero.
 * A finished one is marked "changed since" when one of its transactions'
 * amount, date or account changes, or it is deleted.
 *
 * @property int $id
 * @property int $account_id
 * @property CarbonImmutable $statement_date
 * @property int $closing_balance_minor Keep's sign: a card's amount owed is minus
 * @property string $state open or finished
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $changed_at
 * @property int|null $changed_transaction_id
 * @property-read Account $account
 */
#[Unguarded]
class Reconciliation extends Model
{
    public const OPEN = 'open';

    public const FINISHED = 'finished';

    protected function casts(): array
    {
        return [
            'statement_date' => DateOnly::class,
            'closing_balance_minor' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
            'changed_transaction_id' => 'integer',
        ];
    }

    public function closingBalance(): Money
    {
        return Money::ofMinor($this->closing_balance_minor);
    }

    public function isOpen(): bool
    {
        return $this->state === self::OPEN;
    }

    public function isFinished(): bool
    {
        return $this->state === self::FINISHED;
    }

    public function isChangedSince(): bool
    {
        return $this->changed_at !== null;
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}

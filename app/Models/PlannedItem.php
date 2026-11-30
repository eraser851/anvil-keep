<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-time expected item (Keep 0.4, X9): a date, an account, an amount in
 * or out, a name, optionally a category or the account a transfer goes to.
 * It is counted in cash flow on its date until it is linked to the
 * transaction that paid it (done).
 *
 * @property int $id
 * @property CarbonImmutable $date
 * @property int $account_id
 * @property int $amount_minor
 * @property string $name
 * @property int|null $category_id
 * @property int|null $transfer_account_id
 * @property int|null $transaction_id
 * @property-read Account $account
 * @property-read Category|null $category
 * @property-read Account|null $transferAccount
 * @property-read Transaction|null $transaction
 */
#[Unguarded]
class PlannedItem extends Model
{
    protected function casts(): array
    {
        return [
            'date' => DateOnly::class,
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'category_id' => 'integer',
            'transfer_account_id' => 'integer',
            'transaction_id' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    public function isDone(): bool
    {
        return $this->transaction_id !== null;
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function transferAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'transfer_account_id');
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'date' => $this->date->format('Y-m-d'),
            'account_id' => $this->account_id,
            'amount' => $this->amount()->toPlainString(),
            'name' => $this->name,
            'category_id' => $this->category_id,
            'transfer_account_id' => $this->transfer_account_id,
            'transaction_id' => $this->transaction_id,
        ];
    }
}

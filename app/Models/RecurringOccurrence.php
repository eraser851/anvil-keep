<?php

namespace App\Models;

use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An expected date of a recurring item, and the transaction that paid it.
 *
 * @property int $id
 * @property int $recurring_item_id
 * @property CarbonImmutable $due_date
 * @property int|null $transaction_id
 * @property CarbonImmutable|null $skipped_at when a person skipped this one occurrence (Keep 0.4, X9)
 * @property-read RecurringItem $item
 * @property-read Transaction|null $transaction
 */
#[Unguarded]
class RecurringOccurrence extends Model
{
    protected function casts(): array
    {
        return [
            'recurring_item_id' => 'integer',
            'due_date' => DateOnly::class,
            'transaction_id' => 'integer',
            'skipped_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<RecurringItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(RecurringItem::class, 'recurring_item_id');
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}

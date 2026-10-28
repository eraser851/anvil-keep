<?php

namespace App\Models;

use App\Money\Money;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a split transaction (Keep 0.2, plan decision V4): a category
 * (or none yet), a signed amount and an optional memo. The lines of a
 * transaction add up exactly to it.
 *
 * @property int $id
 * @property int $transaction_id
 * @property int $position
 * @property int|null $category_id
 * @property int $amount_minor
 * @property string|null $memo
 * @property-read Category|null $category
 * @property-read Transaction $transaction
 */
#[Unguarded]
class TransactionSplit extends Model
{
    protected function casts(): array
    {
        return [
            'transaction_id' => 'integer',
            'position' => 'integer',
            'category_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}

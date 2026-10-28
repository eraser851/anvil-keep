<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moved in envelope mode (Keep 0.2, plan decision V3): from one
 * category to another, or from "To assign" to a category (no from category),
 * in the month of its date.
 *
 * @property int $id
 * @property CarbonImmutable $date
 * @property int|null $from_category_id
 * @property int $to_category_id
 * @property int $amount_minor
 * @property string|null $memo
 * @property int|null $user_id
 * @property-read Category|null $from
 * @property-read Category $to
 */
#[Unguarded]
class BudgetMove extends Model
{
    protected function casts(): array
    {
        return [
            'date' => DateOnly::class,
            'from_category_id' => 'integer',
            'to_category_id' => 'integer',
            'amount_minor' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<Category, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'from_category_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'to_category_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A category's budget from a month on (Keep 0.2, plan decision V1): it holds
 * until a later month sets another. $0.00 means no amount. For a money-in
 * category, what you expect to come in.
 *
 * @property int $id
 * @property string $month "2026-10"
 * @property int $category_id
 * @property int $amount_minor
 * @property-read Category $category
 */
#[Unguarded]
class BudgetAmount extends Model
{
    protected function casts(): array
    {
        return ['category_id' => 'integer', 'amount_minor' => 'integer'];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}

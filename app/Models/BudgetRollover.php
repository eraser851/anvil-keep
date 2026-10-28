<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A category whose leftover, or overspending, carries into the next month
 * (Keep 0.2, plan decision V2). Categories not listed start each month fresh.
 *
 * @property int $id
 * @property int $category_id
 * @property-read Category $category
 */
#[Unguarded]
class BudgetRollover extends Model
{
    protected function casts(): array
    {
        return ['category_id' => 'integer'];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}

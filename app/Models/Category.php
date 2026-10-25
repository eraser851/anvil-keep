<?php

namespace App\Models;

use App\Categories\CategoryKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A category, such as Food › Groceries. Its kind (money in or money out) is
 * its own (mockup question KM18).
 *
 * @property int $id
 * @property int $category_group_id
 * @property string $name
 * @property CategoryKind $kind
 * @property int $position
 * @property CarbonImmutable|null $retired_at
 * @property-read CategoryGroup $group
 */
#[Unguarded]
class Category extends Model
{
    protected function casts(): array
    {
        return [
            'kind' => CategoryKind::class,
            'position' => 'integer',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CategoryGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CategoryGroup::class, 'category_group_id');
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /** "Food › Groceries". */
    public function label(): string
    {
        return $this->group->name." \u{203A} ".$this->name;
    }
}

<?php

namespace App\Models;

use App\Categories\CategoryKind;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of categories, such as Food (plan decision K5: one level of groups).
 * Its kind is the kind a new category in it starts with.
 *
 * @property int $id
 * @property string $name
 * @property CategoryKind $kind
 * @property int $position
 */
#[Unguarded]
class CategoryGroup extends Model
{
    protected function casts(): array
    {
        return ['kind' => CategoryKind::class, 'position' => 'integer'];
    }

    /** @return HasMany<Category, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class)->orderBy('position')->orderBy('id');
    }
}

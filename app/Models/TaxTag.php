<?php

namespace App\Models;

use App\Taxes\TagPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tax tag (Keep 0.6, plan section A): a label from a list the person keeps,
 * meaning "I may want this at tax time". It is not a category. Its purpose
 * only decides where its total appears.
 *
 * @property int $id
 * @property string $name
 * @property TagPurpose $purpose
 * @property string|null $note
 * @property int $position
 * @property CarbonImmutable|null $retired_at
 */
#[Unguarded]
class TaxTag extends Model
{
    protected function casts(): array
    {
        return [
            'purpose' => TagPurpose::class,
            'position' => 'integer',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<TaxTagLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(TaxTagLink::class);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * What the tag is, for the activity history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->name,
            'purpose' => $this->purpose->value,
            'note' => $this->note,
            'position' => $this->position,
        ];
    }
}

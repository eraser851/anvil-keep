<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item typed by hand for a tax year under a tag (Keep 0.6, plan section D,
 * Z13): a gift not in money at the value the person states. Keep values
 * nothing. App\Taxes\ManualItemService adds, changes and removes them.
 *
 * @property int $id
 * @property int $tax_year
 * @property int $tax_tag_id
 * @property CarbonImmutable $date
 * @property string $recipient
 * @property string|null $description
 * @property int $amount_minor
 * @property string|null $note
 * @property-read TaxTag $tag
 * @property int|null $tax_document_id the document in the vault it came from or that supports it (Keep 0.6)
 * @property-read TaxDocument|null $document
 */
#[Unguarded]
class TaxManualItem extends Model
{
    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'tax_tag_id' => 'integer',
            'date' => DateOnly::class,
            'amount_minor' => 'integer',
            'tax_document_id' => 'integer',
        ];
    }

    /** @return BelongsTo<TaxTag, $this> */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(TaxTag::class, 'tax_tag_id');
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return array<string, mixed> what the history keeps of it */
    public function snapshot(): array
    {
        return [
            'tax_year' => $this->tax_year,
            'tag' => $this->tag?->name,
            'date' => $this->date->format('Y-m-d'),
            'recipient' => $this->recipient,
            'description' => $this->description,
            'amount' => $this->amount_minor,
            'note' => $this->note,
            'document' => $this->tax_document_id === null ? null : $this->document?->title,
        ];
    }

    /** @return BelongsTo<TaxDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(TaxDocument::class, 'tax_document_id');
    }
}

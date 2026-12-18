<?php

namespace App\Models;

use App\Attachments\AttachmentType;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A paper kept for a tax year in the vault (Keep 0.6, plan section B, Z7 and
 * Z8): its title, kind, who sent it, when it came, a note, and its file,
 * encrypted (StoredFile). A row copied from last year's list is "expected"
 * and has no file until one is added. Removing one sets removed_at: it waits
 * under "Removed" for 30 days, then goes with its file
 * (App\Taxes\DocumentService).
 *
 * @property int $id
 * @property int $tax_year
 * @property string $title
 * @property string $kind one of KINDS' keys
 * @property string|null $from_name
 * @property CarbonImmutable|null $received_on
 * @property string|null $note
 * @property int|null $stored_file_id
 * @property string|null $original_name
 * @property string|null $media_type
 * @property bool $expected
 * @property int|null $added_by
 * @property CarbonImmutable|null $removed_at
 * @property-read StoredFile|null $storedFile
 */
#[Unguarded]
class TaxDocument extends Model
{
    /** The kinds, in the order the form lists them (plan section B). */
    public const KINDS = [
        'wage_statement' => 'Wage statement',
        'brokerage_statement' => 'Brokerage statement',
        'interest_or_dividends' => 'Interest or dividends',
        'receipt' => 'Receipt',
        'letter' => 'Letter',
        'other' => 'Other',
    ];

    /** How long a removed document waits under "Removed" before it goes with its file. */
    public const KEEP_REMOVED_DAYS = 30;

    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'received_on' => DateOnly::class,
            'stored_file_id' => 'integer',
            'expected' => 'boolean',
            'added_by' => 'integer',
            'removed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<TaxDocument>  $query
     * @return Builder<TaxDocument>
     */
    public function scopeKept(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function storedFile(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class);
    }

    /** @return HasMany<TaxDocumentLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(TaxDocumentLink::class);
    }

    public function hasFile(): bool
    {
        return $this->stored_file_id !== null;
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? 'Other';
    }

    /** "PDF", "JPEG"... */
    public function typeLabel(): string
    {
        return $this->media_type === null ? '' : AttachmentType::label($this->media_type);
    }

    /**
     * What it is, for the activity history (never the file's bytes).
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'tax_year' => $this->tax_year,
            'title' => $this->title,
            'kind' => $this->kind,
            'from' => $this->from_name,
            'received_on' => $this->received_on?->format('Y-m-d'),
            'note' => $this->note,
            'file' => $this->original_name,
            'expected' => $this->expected,
        ];
    }
}

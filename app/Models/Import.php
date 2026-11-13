<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One statement file brought in. It is never deleted; undoing it removes the
 * transactions it added and records when (mockup question KM13).
 *
 * @property int $id
 * @property string $file_name
 * @property string $file_hash
 * @property int $file_size
 * @property string $format
 * @property string|null $format_version
 * @property string|null $institution
 * @property int|null $account_id
 * @property string|null $csv_mapping
 * @property string|null $pending_token the waiting file it came from (Keep 0.3), so it is imported once
 * @property int $row_count
 * @property int $added_count
 * @property int $duplicate_count
 * @property int $skipped_count
 * @property int $already_count
 * @property int $unreadable_count
 * @property int $before_opening_count
 * @property int $account_skipped_count
 * @property int|null $user_id
 * @property CarbonImmutable $imported_at
 * @property CarbonImmutable|null $undone_at
 * @property int|null $undone_by
 * @property int $removed_count
 */
#[Unguarded]
class Import extends Model
{
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'row_count' => 'integer',
            'added_count' => 'integer',
            'duplicate_count' => 'integer',
            'skipped_count' => 'integer',
            'already_count' => 'integer',
            'unreadable_count' => 'integer',
            'before_opening_count' => 'integer',
            'account_skipped_count' => 'integer',
            'removed_count' => 'integer',
            'imported_at' => 'immutable_datetime',
            'undone_at' => 'immutable_datetime',
        ];
    }

    public function isUndone(): bool
    {
        return $this->undone_at !== null;
    }

    /** @return array<string, mixed>|null */
    public function mapping(): ?array
    {
        return $this->csv_mapping === null ? null : json_decode($this->csv_mapping, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<ImportStatement, $this> */
    public function statements(): HasMany
    {
        return $this->hasMany(ImportStatement::class)->orderBy('position');
    }

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class)->orderBy('line');
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}

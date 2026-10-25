<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry of the activity history (plan decision K4). Entries are only ever
 * added; App\History\History writes them.
 *
 * @property int $id
 * @property CarbonImmutable $happened_at
 * @property int|null $user_id
 * @property string $action
 * @property string $subject_type
 * @property int|null $subject_id
 * @property int|null $account_id
 * @property int|null $import_id
 * @property string|null $batch
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 */
#[Unguarded]
#[Table(name: 'activity_history', timestamps: false)]
class HistoryEntry extends Model
{
    protected function casts(): array
    {
        return [
            'happened_at' => 'immutable_datetime',
            'subject_id' => 'integer',
            'account_id' => 'integer',
            'import_id' => 'integer',
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }
}

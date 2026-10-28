<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A proposal you dismissed: the same payee, the same way, is not offered again.
 *
 * @property int $id
 * @property string $payee
 * @property string $direction in or out
 * @property string|null $rhythm
 * @property CarbonImmutable $dismissed_at
 * @property int|null $user_id
 */
#[Unguarded]
class RecurringDismissal extends Model
{
    protected function casts(): array
    {
        return ['dismissed_at' => 'immutable_datetime', 'user_id' => 'integer'];
    }
}

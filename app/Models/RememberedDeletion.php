<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * An imported transaction you deleted. A later import that has it again shows
 * it as a possible duplicate "deleted before", instead of bringing it back
 * silently (mockup question KM15).
 *
 * @property int $id
 * @property int $account_id
 * @property CarbonImmutable $date
 * @property int $amount_minor
 * @property string|null $bank_text
 * @property string|null $fitid
 * @property int|null $import_id
 * @property int|null $import_line
 * @property CarbonImmutable $deleted_at
 */
#[Unguarded]
class RememberedDeletion extends Model
{
    protected function casts(): array
    {
        return [
            'date' => DateOnly::class,
            'amount_minor' => 'integer',
            'import_id' => 'integer',
            'import_line' => 'integer',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }
}

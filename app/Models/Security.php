<?php

namespace App\Models;

use App\Invest\SecurityType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A security or a coin (Keep 0.5, plan section B), by your own symbol: Keep
 * never looks one up. Two accounts holding the same symbol share one. Its
 * scale is how many decimal places its quantities have. Written only through
 * App\Invest\Securities (and its symbol by a symbol change, App\Invest\
 * ActivityService).
 *
 * @property int $id
 * @property string $symbol
 * @property string $name
 * @property SecurityType $type
 * @property int $scale
 * @property CarbonImmutable|null $retired_at
 */
#[Unguarded]
class Security extends Model
{
    protected function casts(): array
    {
        return [
            'type' => SecurityType::class,
            'scale' => 'integer',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /** "HLI · Harbor Lane Industries", as the pickers list it. */
    public function label(): string
    {
        return $this->symbol.' · '.$this->name;
    }
}

<?php

namespace App\Models;

use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * An item typed by hand for a tax year under a tag (Keep 0.6, plan section D,
 * Z13): a gift not in money at the value the person states, or another item.
 * The screens come in step 8.
 *
 * @property int $id
 * @property int $tax_year
 * @property int $tax_tag_id
 * @property CarbonImmutable $date
 * @property string $recipient
 * @property string|null $description
 * @property int $amount_minor
 * @property string|null $note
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
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A tag the person removed from an item (Keep 0.6, plan section A, Z4): no
 * rule and no category adds it to that item again. Adding it again by hand
 * takes the dismissal away.
 *
 * @property int $id
 * @property int $tax_tag_id
 * @property int|null $transaction_id
 * @property int|null $transaction_split_id
 * @property int|null $rule_id
 */
#[Unguarded]
class TaxTagDismissal extends Model
{
    protected function casts(): array
    {
        return [
            'tax_tag_id' => 'integer',
            'transaction_id' => 'integer',
            'transaction_split_id' => 'integer',
            'rule_id' => 'integer',
        ];
    }
}

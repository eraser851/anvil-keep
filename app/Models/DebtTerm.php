<?php

namespace App\Models;

use App\Plan\Debt\Terms;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A loan's or a card's terms, typed once (Keep 0.4, plan section D): its
 * rate, how interest is worked, an optional promotional rate, whether the
 * rate can change, its minimum payment and its due day. One row per account.
 *
 * @property int $id
 * @property int $account_id
 * @property-read Account $account
 */
#[Unguarded]
class DebtTerm extends Model
{
    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'apr_milli' => 'integer',
            'promo_apr_milli' => 'integer',
            'rate_can_change' => 'boolean',
            'minimum_minor' => 'integer',
            'minimum_percent_milli' => 'integer',
            'minimum_floor_minor' => 'integer',
            'due_day' => 'integer',
        ];
    }

    public function terms(): Terms
    {
        return Terms::fromRow($this->getAttributes());
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}

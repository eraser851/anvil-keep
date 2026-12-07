<?php

namespace App\Models;

use App\Money\Money;
use App\Plan\Debt\Terms;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One debt in a kept plan: its place in the order, what it owed at the end
 * of the plan's start date, and a copy of its terms then.
 *
 * @property int $id
 * @property int $debt_plan_id
 * @property int $account_id
 * @property int $position
 * @property int $start_balance_minor
 * @property-read Account $account
 * @property-read DebtPlan $plan
 */
#[Unguarded]
class DebtPlanDebt extends Model
{
    protected function casts(): array
    {
        return [
            'debt_plan_id' => 'integer',
            'account_id' => 'integer',
            'position' => 'integer',
            'start_balance_minor' => 'integer',
            'apr_milli' => 'integer',
            'promo_apr_milli' => 'integer',
            'rate_can_change' => 'boolean',
            'minimum_minor' => 'integer',
            'minimum_percent_milli' => 'integer',
            'minimum_floor_minor' => 'integer',
            'due_day' => 'integer',
        ];
    }

    public function startBalance(): Money
    {
        return Money::ofMinor($this->start_balance_minor);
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

    /** @return BelongsTo<DebtPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(DebtPlan::class, 'debt_plan_id');
    }
}

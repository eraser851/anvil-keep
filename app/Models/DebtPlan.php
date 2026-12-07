<?php

namespace App\Models;

use App\Money\Money;
use App\Plan\Debt\Order;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A debt payoff plan kept to be tracked (Keep 0.4, plan decisions X11 to
 * X13): its start date, the order chosen, the extra amount and the monthly
 * amount fixed at its start, and a snapshot of each debt's balance and terms
 * then (DebtPlanDebt), so its schedule never changes afterwards. One plan is
 * active at a time; starting again from today keeps the old one, archived
 * and read-only.
 *
 * @property int $id
 * @property string $name
 * @property string $strategy snowball, avalanche or custom
 * @property int $extra_minor
 * @property int $budget_minor
 * @property CarbonImmutable $starts_on
 * @property string $status active or archived
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, DebtPlanDebt> $debts
 */
#[Unguarded]
class DebtPlan extends Model
{
    public const ACTIVE = 'active';

    public const ARCHIVED = 'archived';

    protected function casts(): array
    {
        return [
            'extra_minor' => 'integer',
            'budget_minor' => 'integer',
            'starts_on' => DateOnly::class,
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function order(): Order
    {
        return Order::from($this->strategy);
    }

    public function extra(): Money
    {
        return Money::ofMinor($this->extra_minor);
    }

    public function budget(): Money
    {
        return Money::ofMinor($this->budget_minor);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** @return HasMany<DebtPlanDebt, $this> in the plan's order */
    public function debts(): HasMany
    {
        return $this->hasMany(DebtPlanDebt::class)->orderBy('position');
    }
}

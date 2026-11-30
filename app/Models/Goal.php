<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A savings goal (Keep 0.4, plan decisions X2 and X3): a name, a target
 * amount and an optional target date, and where its money is: a whole
 * account (its saved amount is the account's balance), earmarks inside an
 * account, or recorded by hand. One goal at most is the emergency fund, whose
 * target can be a number of months of essential spending instead (X4).
 * "Reached" is only ever set by a person.
 *
 * @property int $id
 * @property string $name
 * @property int|null $target_minor
 * @property int|null $target_months the emergency fund's target, in months of essentials
 * @property CarbonImmutable|null $target_date
 * @property string $money whole, earmark or by_hand
 * @property int|null $account_id
 * @property bool $is_emergency
 * @property CarbonImmutable $starts_on
 * @property string $status active, reached or archived
 * @property int $position
 * @property-read Account|null $account
 */
#[Unguarded]
class Goal extends Model
{
    public const WHOLE = 'whole';

    public const EARMARK = 'earmark';

    public const BY_HAND = 'by_hand';

    public const ACTIVE = 'active';

    public const REACHED = 'reached';

    public const ARCHIVED = 'archived';

    protected function casts(): array
    {
        return [
            'target_minor' => 'integer',
            'target_months' => 'integer',
            'target_date' => DateOnly::class,
            'account_id' => 'integer',
            'is_emergency' => 'boolean',
            'starts_on' => DateOnly::class,
            'position' => 'integer',
        ];
    }

    public function target(): ?Money
    {
        return $this->target_minor === null ? null : Money::ofMinor($this->target_minor);
    }

    public function isWhole(): bool
    {
        return $this->money === self::WHOLE;
    }

    public function isEarmark(): bool
    {
        return $this->money === self::EARMARK;
    }

    public function isByHand(): bool
    {
        return $this->money === self::BY_HAND;
    }

    /** "Earmarked in Joint Savings", "The whole of Emergency Fund", "Recorded by hand". */
    public function moneyLabel(): string
    {
        return match ($this->money) {
            self::WHOLE => 'The whole of '.($this->account->name ?? 'an account'),
            self::EARMARK => 'Earmarked in '.($this->account->name ?? 'an account'),
            default => 'Recorded by hand',
        };
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<GoalEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(GoalEntry::class)->orderBy('date')->orderBy('id');
    }

    /**
     * What the goal is, for the activity history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->name,
            'target' => $this->target()?->toPlainString(),
            'target_months' => $this->target_months,
            'target_date' => $this->target_date?->format('Y-m-d'),
            'money' => $this->money,
            'account_id' => $this->account_id,
            'is_emergency' => $this->is_emergency,
            'starts_on' => $this->starts_on->format('Y-m-d'),
            'status' => $this->status,
        ];
    }
}

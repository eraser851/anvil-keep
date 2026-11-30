<?php

namespace App\Models;

use App\Money\Money;
use App\Recurring\Rhythm;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bill, a subscription or income that repeats (Keep 0.2, plan decisions
 * V8 to V10): confirmed from detection's proposals, or added by hand. A
 * transfer item (a card's autopay, a loan payment) names the account the
 * money goes to and is never counted as spending.
 *
 * @property int $id
 * @property string $name
 * @property string $kind bill, subscription or income
 * @property string $payee
 * @property int $account_id
 * @property int|null $category_id
 * @property int|null $transfer_account_id
 * @property Rhythm $rhythm
 * @property string|null $month_days
 * @property int $amount_minor
 * @property bool $about
 * @property CarbonImmutable|null $next_date
 * @property int|null $anchor_day the day of the month it falls on (Keep 0.3); a short month uses its last day
 * @property string $status active or cancelled
 * @property CarbonImmutable|null $cancelled_on
 * @property CarbonImmutable|null $ends_on no occurrences after this day (Keep 0.4, X9)
 * @property bool $review
 * @property string $added confirmed or by_hand
 * @property-read Account $account
 * @property-read Category|null $category
 * @property-read Account|null $transferAccount
 */
#[Unguarded]
class RecurringItem extends Model
{
    public const BILL = 'bill';

    public const SUBSCRIPTION = 'subscription';

    public const INCOME = 'income';

    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    public const CONFIRMED = 'confirmed';

    public const BY_HAND = 'by_hand';

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'category_id' => 'integer',
            'transfer_account_id' => 'integer',
            'rhythm' => Rhythm::class,
            'amount_minor' => 'integer',
            'about' => 'boolean',
            'next_date' => DateOnly::class,
            'anchor_day' => 'integer',
            'cancelled_on' => DateOnly::class,
            'ends_on' => DateOnly::class,
            'review' => 'boolean',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function isTransfer(): bool
    {
        return $this->transfer_account_id !== null;
    }

    /** "Bill", "Subscription", "Income" or "Transfer". */
    public function kindLabel(): string
    {
        return $this->isTransfer() ? 'Transfer' : self::kindName($this->kind);
    }

    public static function kindName(string $kind): string
    {
        return match ($kind) {
            self::SUBSCRIPTION => 'Subscription',
            self::INCOME => 'Income',
            default => 'Bill',
        };
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function transferAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'transfer_account_id');
    }

    /** @return HasMany<RecurringOccurrence, $this> */
    public function occurrences(): HasMany
    {
        return $this->hasMany(RecurringOccurrence::class);
    }

    /**
     * What the item is, for the activity history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->name,
            'kind' => $this->kind,
            'payee' => $this->payee,
            'account_id' => $this->account_id,
            'category_id' => $this->category_id,
            'transfer_account_id' => $this->transfer_account_id,
            'rhythm' => $this->rhythm->value,
            'month_days' => $this->month_days,
            'amount' => $this->amount()->toPlainString(),
            'about' => $this->about,
            'next_date' => $this->next_date?->format('Y-m-d'),
            'anchor_day' => $this->anchor_day,
            'status' => $this->status,
            'cancelled_on' => $this->cancelled_on?->format('Y-m-d'),
            'ends_on' => $this->ends_on?->format('Y-m-d'),
            'review' => $this->review,
            'added' => $this->added,
        ];
    }
}

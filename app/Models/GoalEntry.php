<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated amount in an earmarked or by-hand goal (Keep 0.4, X2): plus sets
 * money aside, minus takes it back. It can name the transfer that moved the
 * money.
 *
 * @property int $id
 * @property int $goal_id
 * @property CarbonImmutable $date
 * @property int $amount_minor
 * @property string|null $memo
 * @property int|null $transaction_id
 * @property-read Goal $goal
 * @property-read Transaction|null $transaction
 */
#[Unguarded]
class GoalEntry extends Model
{
    protected function casts(): array
    {
        return [
            'goal_id' => 'integer',
            'date' => DateOnly::class,
            'amount_minor' => 'integer',
            'transaction_id' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<Goal, $this> */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}

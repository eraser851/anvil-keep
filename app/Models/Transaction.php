<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One transaction in one account: a signed amount (plus is money in, minus is
 * money out), a payee, a memo and a category. A transfer between two of your
 * own accounts is two transactions that name each other (transfer_peer_id);
 * a transfer takes no category and never counts as money in or out.
 *
 * @property int $id
 * @property int $account_id
 * @property CarbonImmutable $date
 * @property int $amount_minor
 * @property string $payee
 * @property string|null $bank_text
 * @property string|null $memo
 * @property int|null $category_id
 * @property int|null $transfer_peer_id
 * @property string $source
 * @property int|null $import_id
 * @property int|null $import_line
 * @property string|null $fitid
 * @property-read Account $account
 * @property-read Category|null $category
 * @property-read Transaction|null $peer
 */
#[Unguarded]
class Transaction extends Model
{
    /** Typed in by hand. */
    public const TYPED = 'typed';

    /** Brought in from a statement file. */
    public const IMPORTED = 'import';

    /** Added by Keep as the other side of a transfer you marked. */
    public const OTHER_SIDE = 'other_side';

    protected function casts(): array
    {
        return [
            'date' => DateOnly::class,
            'amount_minor' => 'integer',
            'category_id' => 'integer',
            'transfer_peer_id' => 'integer',
            'import_id' => 'integer',
            'import_line' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    public function isTransfer(): bool
    {
        return $this->transfer_peer_id !== null;
    }

    public function isImported(): bool
    {
        return $this->source === self::IMPORTED;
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

    /** @return BelongsTo<Transaction, $this> */
    public function peer(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transfer_peer_id');
    }

    /** @return BelongsTo<Import, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /**
     * What the transaction is, for the activity history.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'account_id' => $this->account_id,
            'date' => $this->date->format('Y-m-d'),
            'amount' => $this->amount()->toPlainString(),
            'payee' => $this->payee,
            'bank_text' => $this->bank_text,
            'memo' => $this->memo,
            'category_id' => $this->category_id,
            'transfer_peer_id' => $this->transfer_peer_id,
            'source' => $this->source,
            'import_id' => $this->import_id,
            'import_line' => $this->import_line,
            'fitid' => $this->fitid,
        ];
    }
}

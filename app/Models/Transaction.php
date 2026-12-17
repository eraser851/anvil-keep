<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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
 * @property string|null $payee_source bank, tidy, rule or you (empty before 0.2: see payeeSetBy())
 * @property string|null $category_source rule or you (empty before 0.2: see categorySetBy())
 * @property int|null $payee_rule_id
 * @property int|null $category_rule_id
 * @property int|null $transfer_rule_id
 * @property int|null $reconciliation_id the statement it is ticked on (Keep 0.3, W6)
 * @property CarbonImmutable|null $reconciled_on that statement's end date, once it is finished
 * @property int|null $investment_activity_id the mark on a trade leg: the investment activity whose cash it is (Keep 0.5, Y16)
 * @property-read Account $account
 * @property-read Category|null $category
 * @property-read Transaction|null $peer
 * @property-read Collection<int, TransactionSplit> $splits
 * @property-read Collection<int, Attachment> $attachments
 * @property-read Collection<int, TaxTagLink> $tagLinks the tax tags on it as a whole (Keep 0.6); a split one has its tags on its lines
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

    /** Who set a payee or a category (Keep 0.2, plan decision V6). */
    public const BY_BANK = 'bank';

    public const BY_TIDY = 'tidy';

    public const BY_RULE = 'rule';

    public const BY_YOU = 'you';

    protected function casts(): array
    {
        return [
            'date' => DateOnly::class,
            'amount_minor' => 'integer',
            'category_id' => 'integer',
            'transfer_peer_id' => 'integer',
            'import_id' => 'integer',
            'import_line' => 'integer',
            'payee_rule_id' => 'integer',
            'category_rule_id' => 'integer',
            'transfer_rule_id' => 'integer',
            'reconciliation_id' => 'integer',
            'reconciled_on' => DateOnly::class,
            'investment_activity_id' => 'integer',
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

    /**
     * Whether it is a trade leg (Keep 0.5, decision Y16): the cash of an
     * investment buy, sale, reinvestment or cash in lieu. A trade leg is left
     * out of spending and money in and out, as a transfer is, and never needs
     * a category.
     */
    public function isTradeLeg(): bool
    {
        return $this->investment_activity_id !== null;
    }

    /**
     * Whether it is the cash of an investment activity: a trade leg, or the
     * money of a dividend, interest or a stand-alone fee that an activity
     * names as its own (App\Invest\CashLegs). Such a row changes only with its
     * activity.
     */
    public function isInvestmentCash(): bool
    {
        return $this->isTradeLeg() || DB::table('investment_activities')->where('transaction_id', $this->id)->exists();
    }

    public function isImported(): bool
    {
        return $this->source === self::IMPORTED;
    }

    /**
     * Who set the payee: the bank (its text as it came), tidy names, a rule,
     * or you. Transactions from before 0.2 have no record of it: a payee that
     * is still the bank's text is the bank's, any other is yours.
     */
    public function payeeSetBy(): string
    {
        if ($this->payee_source !== null) {
            return $this->payee_source;
        }

        return $this->bank_text !== null && $this->payee === $this->bank_text ? self::BY_BANK : self::BY_YOU;
    }

    /** Who set the category: a rule or you; null when it has none. */
    public function categorySetBy(): ?string
    {
        if ($this->category_id === null) {
            return null;
        }

        return $this->category_source ?? self::BY_YOU;
    }

    /** Whether it is on a finished reconciliation: its statement matched to the cent (Keep 0.3, W6). */
    public function isReconciled(): bool
    {
        return $this->reconciled_on !== null;
    }

    /** Whether it is split into lines (loaded with the splits relation, or asked of the database). */
    public function isSplit(): bool
    {
        return $this->relationLoaded('splits') ? $this->splits->isNotEmpty() : $this->splits()->exists();
    }

    /**
     * Transactions that need a category: not a transfer or a trade leg, and either not split
     * and with no category, or split with a line that has none.
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeNeedingCategory(Builder $query): void
    {
        $query->whereNull('transfer_peer_id')->whereNull('investment_activity_id')->where(function (Builder $q): void {
            $q->where(function (Builder $whole): void {
                $whole->whereNull('category_id')->whereDoesntHave('splits');
            })->orWhereHas('splits', fn (Builder $lines) => $lines->whereNull('category_id'));
        });
    }

    /** @return HasMany<TransactionSplit, $this> */
    public function splits(): HasMany
    {
        return $this->hasMany(TransactionSplit::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Files kept with it, such as a receipt (Keep 0.4, X15), oldest first.
     *
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class)->orderBy('id');
    }

    /**
     * The tax tags on it as a whole (Keep 0.6, plan section A). A split
     * transaction has none: its lines carry them.
     *
     * @return HasMany<TaxTagLink, $this>
     */
    public function tagLinks(): HasMany
    {
        return $this->hasMany(TaxTagLink::class)->orderBy('id');
    }

    /** @return BelongsTo<Rule, $this> */
    public function payeeRule(): BelongsTo
    {
        return $this->belongsTo(Rule::class, 'payee_rule_id');
    }

    /** @return BelongsTo<Rule, $this> */
    public function categoryRule(): BelongsTo
    {
        return $this->belongsTo(Rule::class, 'category_rule_id');
    }

    /** @return BelongsTo<Rule, $this> */
    public function transferRule(): BelongsTo
    {
        return $this->belongsTo(Rule::class, 'transfer_rule_id');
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

    /** @return BelongsTo<Reconciliation, $this> */
    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class);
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

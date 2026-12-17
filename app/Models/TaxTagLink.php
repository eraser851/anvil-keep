<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tax tag on a transaction that isn't split, or on a split line, never both
 * (Keep 0.6, plan section A, decision Z6). Who set it: you, a rule or a
 * category's suggested tag. tax_year is the year the person moved it to,
 * with the reason they typed (Z5); empty, it counts in its date's year.
 *
 * @property int $id
 * @property int $tax_tag_id
 * @property int|null $transaction_id
 * @property int|null $transaction_split_id
 * @property string $set_by you, rule or category
 * @property int|null $rule_id
 * @property int|null $category_id
 * @property int|null $tax_year
 * @property string|null $moved_reason
 * @property-read TaxTag $tag
 * @property-read Transaction|null $transaction
 * @property-read TransactionSplit|null $line
 * @property-read Rule|null $rule
 * @property-read Category|null $category
 */
#[Unguarded]
class TaxTagLink extends Model
{
    public const BY_YOU = 'you';

    public const BY_RULE = 'rule';

    public const BY_CATEGORY = 'category';

    protected function casts(): array
    {
        return [
            'tax_tag_id' => 'integer',
            'transaction_id' => 'integer',
            'transaction_split_id' => 'integer',
            'rule_id' => 'integer',
            'category_id' => 'integer',
            'tax_year' => 'integer',
        ];
    }

    /** @return BelongsTo<TaxTag, $this> */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(TaxTag::class, 'tax_tag_id');
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return BelongsTo<TransactionSplit, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(TransactionSplit::class, 'transaction_split_id');
    }

    /** @return BelongsTo<Rule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(Rule::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}

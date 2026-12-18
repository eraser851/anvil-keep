<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a document supports (Keep 0.6, plan section I item 5): a transaction,
 * a split line or a tag, one of them per row. Payments and gifts not in money
 * point at their document themselves (tax_document_id).
 *
 * @property int $id
 * @property int $tax_document_id
 * @property int|null $transaction_id
 * @property int|null $transaction_split_id
 * @property int|null $tax_tag_id
 * @property-read Transaction|null $transaction
 * @property-read TransactionSplit|null $line
 * @property-read TaxTag|null $tag
 */
#[Unguarded]
class TaxDocumentLink extends Model
{
    protected function casts(): array
    {
        return [
            'tax_document_id' => 'integer',
            'transaction_id' => 'integer',
            'transaction_split_id' => 'integer',
            'tax_tag_id' => 'integer',
        ];
    }

    /** @return BelongsTo<TaxDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(TaxDocument::class, 'tax_document_id');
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

    /** @return BelongsTo<TaxTag, $this> */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(TaxTag::class, 'tax_tag_id');
    }
}

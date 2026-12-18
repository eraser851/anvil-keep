<?php

namespace App\Models;

use App\Money\Money;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An estimated payment, or withholding typed from a statement (Keep 0.6, plan
 * section C): what was paid, never what is owed. Its tax year is its own
 * field, not its date's.
 *
 * Three shapes (App\Taxes\PaymentService):
 * - a payment: a date paid and an amount, optionally the transaction or the
 *   split line that paid it (then transaction_id is the line's transaction);
 * - a copied period ("Copy last year's periods"): no amount and no date paid
 *   until the person records it; it counts in no total;
 * - withholding typed from a year-end statement (from_statement): an amount,
 *   and a date only if the person gives one; listed apart from the payments.
 *
 * @property int $id
 * @property int $tax_year
 * @property string $paid_to
 * @property string $kind estimated, extension or other
 * @property string|null $period
 * @property CarbonImmutable|null $due_on
 * @property CarbonImmutable|null $paid_on
 * @property int|null $amount_minor
 * @property int|null $transaction_id
 * @property int|null $transaction_split_id
 * @property bool $from_statement
 * @property string|null $note
 * @property-read Transaction|null $transaction
 * @property-read TransactionSplit|null $line
 * @property int|null $tax_document_id the document in the vault it came from or that supports it (Keep 0.6)
 * @property-read TaxDocument|null $document
 */
#[Unguarded]
class TaxPayment extends Model
{
    public const ESTIMATED = 'estimated';

    public const EXTENSION = 'extension';

    public const OTHER = 'other';

    /** The kinds, as the form and the lists name them. */
    public const KINDS = [self::ESTIMATED => 'Estimated', self::EXTENSION => 'With an extension', self::OTHER => 'Other'];

    /** Who it was paid to: a short list (Z18: United States words, for the person to read as theirs). */
    public const PAYEES = ['Federal', 'State', 'Other'];

    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'due_on' => DateOnly::class,
            'paid_on' => DateOnly::class,
            'amount_minor' => 'integer',
            'transaction_id' => 'integer',
            'transaction_split_id' => 'integer',
            'tax_document_id' => 'integer',
            'from_statement' => 'boolean',
        ];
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

    /** A copied period not yet recorded: no amount yet. */
    public function isWaiting(): bool
    {
        return $this->amount_minor === null;
    }

    public function amount(): ?Money
    {
        return $this->amount_minor === null ? null : Money::ofMinor($this->amount_minor);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? 'Other';
    }

    /** "Federal · Estimated" */
    public function label(): string
    {
        return $this->paid_to.' · '.$this->kindLabel();
    }

    /** What the history and the lists call it: "2026, Federal, 4th quarter". */
    public function name(): string
    {
        return $this->tax_year.', '.$this->paid_to.($this->period !== null && $this->period !== '' ? ', '.$this->period : '');
    }

    /** @return array<string, mixed> what the history keeps of it */
    public function snapshot(): array
    {
        return [
            'tax_year' => $this->tax_year,
            'paid_to' => $this->paid_to,
            'kind' => $this->kind,
            'period' => $this->period,
            'due_on' => $this->due_on?->format('Y-m-d'),
            'paid_on' => $this->paid_on?->format('Y-m-d'),
            'amount' => $this->amount_minor,
            'transaction_id' => $this->transaction_id,
            'transaction_split_id' => $this->transaction_split_id,
            'from_statement' => $this->from_statement,
            'note' => $this->note,
            'document' => $this->tax_document_id === null ? null : $this->document?->title,
        ];
    }

    /** @return BelongsTo<TaxDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(TaxDocument::class, 'tax_document_id');
    }
}

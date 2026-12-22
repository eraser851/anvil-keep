<?php

namespace App\Taxes;

use App\History\Action;
use App\History\History;
use App\Models\TaxDocument;
use App\Models\TaxPayment;
use App\Models\TaxTarget;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Support\Saving;
use App\Support\Show;
use Illuminate\Support\Facades\DB;

/**
 * Records tax payments, withholding typed from a statement, copied periods
 * and targets (Keep 0.6, plan section C; Z11, Z12). What was paid, never what
 * is owed: Keep suggests no target and no due date, and says nothing about a
 * difference but the subtraction.
 *
 * - A payment's tax year is its own field, chosen, not taken from its date.
 * - Linked to the transaction or split line that paid it, its amount must
 *   equal that item's money out, or the link is refused with the difference.
 *   One payment per transaction or line. A transfer, or money in, is not a
 *   payment.
 * - Recording a payment never moves a tag to another tax year: that is the
 *   person's, on the transaction's page, with a reason (Z5).
 * - Every change is in the history: the payment's own, and the transaction's
 *   when it is linked or unlinked.
 */
final class PaymentService
{
    /**
     * Record a payment (or withholding from a statement).
     *
     * @param  array{tax_year: int, paid_to: string, kind: string, period?: string|null, due_on?: string|null, paid_on?: string|null, amount: Money, from_statement?: bool, note?: string|null}  $values
     */
    public function record(array $values, Transaction|TransactionSplit|null $paidBy = null): TaxPayment
    {
        return DB::transaction(function () use ($values, $paidBy): TaxPayment {
            $payment = new TaxPayment;
            $this->fill($payment, $values, $paidBy);
            $payment->save();
            History::record(Action::TAX_PAYMENT_ADDED, 'tax_payment', $payment->id, null, $payment->snapshot());
            $this->linkedHistory($payment, null);

            return $payment;
        });
    }

    /**
     * Change a payment, or record a copied period: every field as given. The
     * link stays unless $paidBy says otherwise ($unlink takes it off).
     *
     * @param  array{tax_year: int, paid_to: string, kind: string, period?: string|null, due_on?: string|null, paid_on?: string|null, amount: Money, from_statement?: bool, note?: string|null}  $values
     */
    public function update(TaxPayment $payment, array $values, Transaction|TransactionSplit|null $paidBy = null, bool $unlink = false): TaxPayment
    {
        return Saving::run(function () use ($payment, $values, $paidBy, $unlink): TaxPayment {
            $payment->refresh();
            $paidBy?->refresh();
            $before = $payment->snapshot();
            $current = $unlink ? null : ($paidBy ?? $payment->line ?? $payment->transaction);
            $this->fill($payment, $values, $current);

            if (! $payment->isDirty()) {
                return $payment;
            }

            $payment->save();
            $after = $payment->snapshot();
            $changed = array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before)));
            History::record(Action::TAX_PAYMENT_EDITED, 'tax_payment', $payment->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            $this->linkedHistory($payment, $before);

            return $payment;
        });
    }

    public function remove(TaxPayment $payment): void
    {
        Saving::run(function () use ($payment): void {
            $payment->refresh();

            $before = $payment->snapshot();
            $id = $payment->id;

            if ($payment->transaction_id !== null && Transaction::query()->whereKey($payment->transaction_id)->exists()) {
                History::record(Action::TRANSACTION_PAYMENT_UNLINKED, 'transaction', $payment->transaction_id, ['payment' => $payment->name()], null, ['account_id' => $payment->transaction?->account_id]);
            }

            $payment->delete();
            History::record(Action::TAX_PAYMENT_REMOVED, 'tax_payment', $id, $before, null);
        });
    }

    /**
     * "Copy last year's periods": for each of the year before's payments and
     * periods (not a statement's withholding), the same payee, kind and period
     * label for the year, with any due date the person typed moved one year
     * later, and no amount or date paid until the person records it. A
     * period already there for the year (same payee, kind and label) isn't
     * copied again.
     *
     * @return int how many periods were made
     */
    public function copyPeriods(int $year): int
    {
        return Saving::run(function () use ($year): int {
            $made = 0;

            foreach ($this->periodsToCopy($year) as $row) {
                $copy = TaxPayment::query()->create([
                    'tax_year' => $year,
                    'paid_to' => $row['from']->paid_to,
                    'kind' => $row['from']->kind,
                    'period' => $row['from']->period,
                    'due_on' => $row['due_on'],
                    'paid_on' => null,
                    'amount_minor' => null,
                    'from_statement' => false,
                ]);
                History::record(Action::TAX_PAYMENT_ADDED, 'tax_payment', $copy->id, null, $copy->snapshot() + ['copied_from' => $year - 1]);
                $made++;
            }

            return $made;
        });
    }

    /**
     * What "Copy last year's periods" would make for a year: the year
     * before's payments and periods by date paid, each with its due date a
     * year later (nothing when none was typed), less those already there.
     *
     * @return list<array{from: TaxPayment, due_on: string|null}>
     */
    public function periodsToCopy(int $year): array
    {
        $there = TaxPayment::query()->where('tax_year', $year)->get()
            ->map(fn (TaxPayment $p): string => mb_strtolower($p->paid_to.'|'.$p->kind.'|'.$p->period))->all();
        $rows = [];

        foreach (TaxPayment::query()->where('tax_year', $year - 1)->where('from_statement', false)->orderByRaw('paid_on is null')->orderBy('paid_on')->orderBy('due_on')->orderBy('id')->get() as $p) {
            $key = mb_strtolower($p->paid_to.'|'.$p->kind.'|'.$p->period);

            if (in_array($key, $there, true)) {
                continue;
            }

            $there[] = $key;
            $rows[] = ['from' => $p, 'due_on' => $p->due_on?->addYearNoOverflow()->format('Y-m-d')];
        }

        return $rows;
    }

    /** A target the person types for a year and a payee (Z12), or a change to it. */
    public function setTarget(int $year, string $paidTo, Money $amount, ?string $note): TaxTarget
    {
        if (! $amount->isPositive()) {
            throw new FieldRefused('Enter your target, more than '.Money::zero()->format().'.', 'amount');
        }

        return Saving::run(function () use ($year, $paidTo, $amount, $note): TaxTarget {
            $target = TaxTarget::query()->firstOrNew(['tax_year' => $year, 'paid_to' => $paidTo]);
            $before = $target->exists ? ['tax_year' => $year, 'paid_to' => $paidTo, 'amount' => $target->amount_minor, 'note' => $target->note] : null;
            $target->amount_minor = $amount->minor();
            $target->note = self::text($note);

            if ($target->exists && ! $target->isDirty()) {
                return $target;
            }

            $target->save();
            History::record(Action::TAX_TARGET_SET, 'tax_target', $target->id, $before, ['tax_year' => $year, 'paid_to' => $paidTo, 'amount' => $target->amount_minor, 'note' => $target->note]);

            return $target;
        });
    }

    public function removeTarget(TaxTarget $target): void
    {
        Saving::run(function () use ($target): void {
            $target->refresh();

            $before = ['tax_year' => $target->tax_year, 'paid_to' => $target->paid_to, 'amount' => $target->amount_minor, 'note' => $target->note];
            $id = $target->id;
            $target->delete();
            History::record(Action::TAX_TARGET_REMOVED, 'tax_target', $id, $before, null);
        });
    }

    /**
     * A transaction about to be deleted: each payment it (or one of its
     * lines) paid stays, unlinked, and says so in its history. The database
     * unlinks it; this only writes the history first.
     */
    public static function forgetTransaction(Transaction $transaction): void
    {
        foreach (TaxPayment::query()->where('transaction_id', $transaction->id)->get() as $payment) {
            History::record(Action::TAX_PAYMENT_UNLINKED, 'tax_payment', $payment->id, ['why' => 'transaction', 'transaction_id' => $transaction->id, 'transaction_split_id' => $payment->transaction_split_id], null);
        }
    }

    /**
     * Before a transaction's lines are written again (split, re-saved or
     * undone): which payments each line paid, by its position.
     *
     * @return array<int, list<int>> line position => payment ids
     */
    public static function linesBefore(Transaction $transaction): array
    {
        $positions = TransactionSplit::query()->where('transaction_id', $transaction->id)->pluck('position', 'id');
        $out = [];

        foreach (TaxPayment::query()->whereIn('transaction_split_id', $positions->keys())->get(['id', 'transaction_split_id']) as $payment) {
            $out[(int) $positions[$payment->transaction_split_id]][] = $payment->id;
        }

        return $out;
    }

    /**
     * After the lines are written again: a payment a line paid follows the
     * new line at the same position; with no such line (the split undone, or
     * fewer lines), it stays linked to the transaction as a whole, and its
     * history says so. Its amount is never changed: if it no longer equals
     * the money out, the Payments tab shows both.
     *
     * @param  array<int, list<int>>  $before  linesBefore()
     */
    public static function linesAfter(Transaction $transaction, array $before): void
    {
        if ($before === []) {
            return;
        }

        $lines = TransactionSplit::query()->where('transaction_id', $transaction->id)->pluck('id', 'position');

        foreach ($before as $position => $ids) {
            $line = $lines[$position] ?? null;
            TaxPayment::query()->whereIn('id', $ids)->update(['transaction_split_id' => $line, 'transaction_id' => $transaction->id]);

            if ($line === null) {
                foreach ($ids as $id) {
                    History::record(Action::TAX_PAYMENT_UNLINKED, 'tax_payment', $id, ['why' => 'line', 'transaction_id' => $transaction->id], null);
                }
            }
        }
    }

    /**
     * Set the fields and the link, refusing what isn't a payment as given.
     *
     * @param  array<string, mixed>  $values
     */
    private function fill(TaxPayment $payment, array $values, Transaction|TransactionSplit|null $paidBy): void
    {
        $fromStatement = (bool) ($values['from_statement'] ?? false);
        $amount = $values['amount'];

        if (! in_array($values['kind'], array_keys(TaxPayment::KINDS), true)) {
            throw new FieldRefused('Choose the kind of payment.', 'kind');
        }

        if (! $amount instanceof Money || ! $amount->isPositive()) {
            throw new FieldRefused('Enter the amount '.($fromStatement ? 'on the statement' : 'paid').', more than '.Money::zero()->format().'.', 'amount');
        }

        if (! $fromStatement && ($values['paid_on'] ?? null) === null) {
            throw new FieldRefused('Enter the date it was paid.', 'paid_on');
        }

        if ($fromStatement && $paidBy !== null) {
            throw new FieldRefused('A figure from a statement isn\'t paid by one of your transactions, so it can\'t be linked to one.', 'from_statement');
        }

        if ($paidBy !== null) {
            $this->checkLink($payment, $paidBy, $amount);
        }

        $payment->tax_year = (int) $values['tax_year'];
        $payment->paid_to = (string) $values['paid_to'];
        $payment->kind = (string) $values['kind'];
        $payment->period = self::text($values['period'] ?? null);
        $payment->due_on = $values['due_on'] ?? null;
        $payment->paid_on = $values['paid_on'] ?? null;
        $payment->amount_minor = $amount->minor();
        $payment->from_statement = $fromStatement;
        $payment->note = self::text($values['note'] ?? null);
        $payment->transaction_id = $paidBy === null ? null : ($paidBy instanceof TransactionSplit ? $paidBy->transaction_id : $paidBy->id);
        $payment->transaction_split_id = $paidBy instanceof TransactionSplit ? $paidBy->id : null;

        // Keep 0.6, the vault: the document it came from (a statement) or that shows it, if the person names one.
        if (array_key_exists('document', $values)) {
            $document = $values['document'] === null ? null : TaxDocument::query()->kept()->find((int) $values['document']);
            $payment->tax_document_id = $document?->id;
            $payment->unsetRelation('document');
        }
    }

    /** The link's rules: money out, not a transfer, one payment per item, the same amount. */
    private function checkLink(TaxPayment $payment, Transaction|TransactionSplit $paidBy, Money $amount): void
    {
        $transaction = $paidBy instanceof TransactionSplit ? $paidBy->transaction : $paidBy;
        $what = $paidBy instanceof TransactionSplit ? 'the linked line' : 'the linked transaction';

        if ($transaction->isTransfer() || $transaction->isTradeLeg()) {
            throw new FieldRefused($transaction->payee.' on '.Show::shortDay($transaction->date).' is a transfer between your accounts, not a payment, so it can\'t be linked.');
        }

        $out = $paidBy->amount()->negated();

        if (! $out->isPositive()) {
            throw new FieldRefused($transaction->payee.' on '.Show::shortDay($transaction->date).' is money in, not money out, so it can\'t be linked as a payment.');
        }

        $taken = TaxPayment::query()->where('id', '!=', $payment->id ?? 0)
            ->when($paidBy instanceof TransactionSplit,
                fn ($q) => $q->where('transaction_split_id', $paidBy->id),
                fn ($q) => $q->where('transaction_id', $paidBy->id)->whereNull('transaction_split_id'))
            ->first();

        if ($taken !== null) {
            throw new FieldRefused(ucfirst($what).' is already recorded as the payment '.$taken->name().'.');
        }

        if (! $amount->equals($out)) {
            throw new FieldRefused(sprintf(
                'The payment is %s; %s paid %s out. The difference is %s.',
                $amount->format(),
                $what,
                $out->format(),
                $amount->minus($out)->abs()->format(),
            ), 'amount');
        }
    }

    /**
     * The transaction's own history when a payment is linked to it or taken off it.
     *
     * @param  array<string, mixed>|null  $before  the payment's snapshot before, null for a new one
     */
    private function linkedHistory(TaxPayment $payment, ?array $before): void
    {
        $was = $before['transaction_id'] ?? null;
        $wasLine = $before['transaction_split_id'] ?? null;
        $now = $payment->transaction_id;

        if ($was === $now && $wasLine === $payment->transaction_split_id) {
            return;
        }

        if ($was !== null && Transaction::query()->whereKey($was)->exists()) {
            $name = $before['tax_year'].', '.$before['paid_to'].($before['period'] !== null ? ', '.$before['period'] : '');
            History::record(Action::TRANSACTION_PAYMENT_UNLINKED, 'transaction', (int) $was, ['payment' => $name], null);
        }

        if ($now !== null) {
            History::record(Action::TRANSACTION_PAYMENT_LINKED, 'transaction', $now, null, ['payment' => $payment->name(), 'tax_payment_id' => $payment->id]);
        }
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === null || $value === '' ? null : $value;
    }
}

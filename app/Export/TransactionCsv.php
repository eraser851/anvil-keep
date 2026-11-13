<?php

namespace App\Export;

use App\Models\Transaction;
use App\Money\Currency;
use App\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * Transactions as CSV (Keep 0.3, plan decision W7; mockup question WM14),
 * oldest first:
 *
 * Date, Account, Payee, Bank text, Category, Memo, Amount, Currency,
 * Transfer account, Reconciled, Transaction id, Split line, Bank id.
 *
 * - By split line (the default): a split transaction is one row per line,
 *   each with the transaction's id and the line's number, so the lines can
 *   be put back together; a line's memo is its own, or the transaction's
 *   when it has none.
 * - By transaction: one row each; a split one's category says "Split".
 * - A transfer is in both of its accounts, each side naming the other's
 *   account; it has no category.
 * - The amount is a plain decimal with a minus for money out; the category
 *   is "Group › Name"; Reconciled is the statement's end date.
 *
 * Written with CsvWriter: UTF-8 with a byte-order mark, CRLF, formula-safe.
 * Imported back through the mapped import (it recognizes these columns), it
 * gives the same transactions and totals.
 */
final class TransactionCsv
{
    public const HEADER = ['Date', 'Account', 'Payee', 'Bank text', 'Category', 'Memo', 'Amount', 'Currency', 'Transfer account', 'Reconciled', 'Transaction id', 'Split line', 'Bank id'];

    public const BY_LINE = 'lines';

    public const BY_TRANSACTION = 'transactions';

    /**
     * @param  Builder<Transaction>  $query  the list's filters (TransactionList::query() with both sides)
     * @return array{contents: string, rows: int, transactions: int}
     */
    public function write(Builder $query, string $mode = self::BY_LINE): array
    {
        $csv = new CsvWriter(self::HEADER);
        $currency = Currency::current()->code;
        $transactions = 0;

        $query->with(['account', 'category.group', 'peer.account', 'splits.category.group'])->orderBy('date')->orderBy('id');

        // A preview asks for a few rows; a whole file is read in chunks.
        foreach ($query->getQuery()->limit !== null ? $query->get() : $query->lazy(500) as $t) {
            $transactions++;
            $split = $mode === self::BY_LINE && $t->splits->isNotEmpty();
            $lines = $split
                ? $t->splits->values()->map(fn ($l, int $i): array => [$l->category?->label(), $l->memo ?? $t->memo, $l->amount(), (string) ($i + 1)])->all()
                : [[$t->splits->isNotEmpty() ? 'Split' : $t->category?->label(), $t->memo, $t->amount(), '']];

            foreach ($lines as [$category, $memo, $amount, $number]) {
                /** @var Money $amount */
                $csv->row([
                    new Plain($t->date->format('Y-m-d')),
                    $t->account->name,
                    $t->payee,
                    $t->bank_text,
                    $category,
                    $memo,
                    new Plain($amount->toPlainString()),
                    new Plain($currency),
                    $t->peer?->account?->name,
                    new Plain($t->reconciled_on?->format('Y-m-d') ?? ''),
                    new Plain((string) $t->id),
                    new Plain($number),
                    $t->fitid,
                ]);
            }
        }

        return ['contents' => $csv->contents(), 'rows' => $csv->count(), 'transactions' => $transactions];
    }
}

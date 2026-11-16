<?php

namespace App\Reconcile;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Reconciliation;
use App\Models\Transaction;

/**
 * What happens to a reconciliation when one of its transactions changes
 * (Keep 0.3, plan decision W6; mockup question WM7). The screens ask first;
 * this is what follows once the change is made:
 *
 * - On a finished statement, a change of amount, date or account, or a
 *   delete, marks the statement "Changed since" and says so in the history.
 *   A category, payee or memo changes nothing here.
 * - A transaction moved to another account leaves the statement it was on
 *   (finished or not), so that statement no longer counts it.
 * - In an unfinished one, a tick whose date moves past the statement's end
 *   is taken off, since the row is no longer on the list.
 *
 * Called by TransactionService and ImportService, inside their database
 * transactions, after the change is saved (or just before a delete).
 */
final class ReconciledChanges
{
    /**
     * @param  array<string, mixed>  $before  TransactionService::described() before the change
     */
    public static function edited(Transaction $transaction, array $before): void
    {
        if ($transaction->reconciliation_id === null) {
            return;
        }

        $reconciliation = Reconciliation::query()->find($transaction->reconciliation_id);

        if ($reconciliation === null) {
            return;
        }

        $after = $transaction->snapshot();
        $changes = [];

        foreach (['amount', 'date', 'account_id'] as $field) {
            if (($before[$field] ?? null) !== $after[$field]) {
                $changes[$field] = [$before[$field] ?? null, $after[$field]];
            }
        }

        if ($changes === []) {
            return;
        }

        if ($reconciliation->isFinished()) {
            self::mark($reconciliation, $transaction, $before, $changes);
        }

        $leaves = isset($changes['account_id'])
            || ($reconciliation->isOpen() && $transaction->date->format('Y-m-d') > $reconciliation->statement_date->format('Y-m-d'));

        if ($leaves) {
            $transaction->reconciliation_id = null;
            $transaction->reconciled_on = null;
            $transaction->saveQuietly();
        }
    }

    /** Before a transaction is deleted: a finished statement it is on is marked "Changed since". */
    public static function deleting(Transaction $transaction): void
    {
        if ($transaction->reconciliation_id === null || $transaction->reconciled_on === null) {
            return;
        }

        $reconciliation = Reconciliation::query()->find($transaction->reconciliation_id);

        if ($reconciliation === null || ! $reconciliation->isFinished()) {
            return;
        }

        $before = $transaction->snapshot();
        self::mark($reconciliation, $transaction, $before, ['deleted' => [$before['amount'], null]]);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    private static function mark(Reconciliation $reconciliation, Transaction $transaction, array $before, array $changes): void
    {
        $reconciliation->changed_at = Clock::utc();
        $reconciliation->changed_transaction_id = $transaction->id;
        $reconciliation->save();

        History::record(Action::RECONCILIATION_CHANGED, 'reconciliation', $reconciliation->id, null, [
            'statement_date' => $reconciliation->statement_date->format('Y-m-d'),
            'transaction_id' => $transaction->id,
            'payee' => $before['payee'] ?? $transaction->payee,
            'date' => $before['date'] ?? $transaction->date->format('Y-m-d'),
            'changes' => $changes,
        ], ['account_id' => $reconciliation->account_id]);
    }
}

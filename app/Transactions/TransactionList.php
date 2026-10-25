<?php

namespace App\Transactions;

use App\Balances\Balances;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Spending's list of transactions (plan item 9), newest first, filtered by
 * account, category, month and search.
 *
 * Across all accounts a transfer shows once, as the side the money left
 * (mockup question KM1); filtered to one account, each side is its own row.
 * Archived accounts are left out unless one is chosen. "Needs a category"
 * finds the transactions with no category that are not transfers.
 */
final class TransactionList
{
    /** The category filter for transactions that need a category. */
    public const NEEDS_CATEGORY = 'none';

    /**
     * @param  int|string|null  $category  a category id, "none" for those that need one, or null for all
     * @param  string|null  $search  part of the payee, the bank's text or the memo, or an amount ("64.00")
     * @return array{rows: Collection<int, Transaction>, total: int}
     */
    public function find(
        ?int $year = null,
        ?int $month = null,
        ?int $accountId = null,
        int|string|null $category = null,
        ?string $search = null,
        int $limit = 30,
        int $offset = 0,
    ): array {
        $query = Transaction::query()->with(['account', 'category.group', 'peer.account']);

        if ($year !== null && $month !== null) {
            $query->whereBetween('date', Balances::month($year, $month));
        }

        if ($accountId !== null) {
            $query->where('account_id', $accountId);
        } else {
            $query->whereIn('account_id', Account::query()->active()->select('id'));
            $query->where(fn (Builder $q) => $q->whereNull('transfer_peer_id')->orWhere('amount_minor', '<', 0));
        }

        if ($category === self::NEEDS_CATEGORY) {
            $query->whereNull('category_id')->whereNull('transfer_peer_id');
        } elseif ($category !== null) {
            $query->where('category_id', (int) $category);
        }

        $search = trim((string) $search);

        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                // A "%" or "_" typed in the search acts as a wildcard on every engine alike.
                $like = '%'.mb_strtolower($search).'%';
                $q->whereRaw('lower(payee) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(bank_text, \'\')) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(memo, \'\')) like ?', [$like]);

                try {
                    $amount = AmountParser::parse($search);

                    if (! $amount->isZero()) {
                        $q->orWhereIn('amount_minor', [$amount->abs()->minor(), -$amount->abs()->minor()]);
                    }
                } catch (AmountException) {
                    // Not an amount: the text search above is the whole search.
                }
            });
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('date')->orderByDesc('id')->offset($offset)->limit($limit)->get();

        return ['rows' => $rows, 'total' => $total];
    }
}

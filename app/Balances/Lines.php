<?php

namespace App\Balances;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one summing function (Keep 0.2, plan risk "splits change how every
 * total is counted"): the money of a stretch of days by category, as
 * Spending, the budget and Home all count it.
 *
 * - Transfers are left out (both sides; mockup question KM1).
 * - A transaction counts its whole amount in its category, unless it is
 *   split: then each line counts in its own category (plan decision V4).
 * - Amounts are signed: a refund (plus) in a money-out category lowers that
 *   category (KM17). Uncategorized money, a whole transaction or a split
 *   line with no category, is added up apart, on the side its sign says.
 *
 * The sums run in the database on whole numbers of cents.
 */
final class Lines
{
    /**
     * The sums for the days from $first to $last, both included, for one
     * account or every account that is not archived.
     */
    public function sums(string $first, string $last, ?int $accountId = null): LineSums
    {
        $scope = function (Builder $query, string $prefix = '') use ($first, $last, $accountId): void {
            $query->whereBetween($prefix.'date', [$first, $last])
                ->whereNull($prefix.'transfer_peer_id')
                ->when(
                    $accountId !== null,
                    fn (Builder $q) => $q->where($prefix.'account_id', $accountId),
                    fn (Builder $q) => $q->whereIn($prefix.'account_id', Account::query()->active()->select('id')),
                );
        };

        // Whole transactions: those with no split lines.
        $whole = Transaction::query();
        $scope($whole);
        $whole->whereNotExists(fn ($q) => $q->selectRaw('1')->from('transaction_splits')->whereColumn('transaction_splits.transaction_id', 'transactions.id'));

        // Split lines, each in its own category.
        $split = TransactionSplit::query()->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id');
        $scope($split, 'transactions.');

        $byCategory = [];

        foreach ((clone $whole)->whereNotNull('category_id')->groupBy('category_id')->selectRaw('category_id, sum(amount_minor) as total')->get() as $row) {
            $byCategory[(int) $row->category_id] = Balances::cents($row->total);
        }

        foreach ((clone $split)->whereNotNull('transaction_splits.category_id')->groupBy('transaction_splits.category_id')->selectRaw('transaction_splits.category_id as category_id, sum(transaction_splits.amount_minor) as total')->get() as $row) {
            $id = (int) $row->category_id;
            $byCategory[$id] = ($byCategory[$id] ?? Money::zero())->plus(Balances::cents($row->total));
        }

        $loose = (clone $whole)->whereNull('category_id')
            ->selectRaw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in')
            ->selectRaw('sum(case when amount_minor < 0 then amount_minor else 0 end) as money_out')
            ->first();

        $looseLines = (clone $split)->whereNull('transaction_splits.category_id')
            ->selectRaw('sum(case when transaction_splits.amount_minor > 0 then transaction_splits.amount_minor else 0 end) as money_in')
            ->selectRaw('sum(case when transaction_splits.amount_minor < 0 then transaction_splits.amount_minor else 0 end) as money_out')
            ->first();

        return new LineSums(
            $byCategory,
            Balances::cents($loose?->money_in)->plus(Balances::cents($looseLines?->money_in)),
            Balances::cents($loose?->money_out)->plus(Balances::cents($looseLines?->money_out))->negated(),
        );
    }

    /** The sums for a month ("2026-10"). */
    public function month(string $month, ?int $accountId = null): LineSums
    {
        [$first, $last] = Balances::month((int) substr($month, 0, 4), (int) substr($month, 5, 2));

        return $this->sums($first, $last, $accountId);
    }
}

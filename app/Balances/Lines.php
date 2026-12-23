<?php

namespace App\Balances;

use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\People\Whose;
use App\Support\Month;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one summing function (Keep 0.2, plan risk "splits change how every
 * total is counted"): the money of a stretch of days by category, as
 * Spending, the budget and Home all count it.
 *
 * - Transfers are left out (both sides; mockup question KM1).
 * - Trade legs are left out too (Keep 0.5, decision Y16): the cash of an
 *   investment buy, sale, reinvestment or cash in lieu, marked with the
 *   activity in transactions.investment_activity_id (App\Invest\CashLegs).
 *   Dividends, interest and stand-alone fees are not marked: they count in
 *   their categories like any money in or out.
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
     * account or every account. Archived accounts are in: what happened in
     * them still happened (Keep 0.3, plan decision W3), and nothing can be
     * added to one while it is archived. A Whose choice counts its own
     * accounts only (Keep 0.7).
     */
    public function sums(string $first, string $last, ?int $accountId = null, ?Whose $whose = null): LineSums
    {
        return $this->grouped($first, $last, $accountId, $whose, false)[''] ?? new LineSums([], Money::zero(), Money::zero());
    }

    /**
     * The sums of every month from one to another, both included, by month
     * ("2026-10"), each as sums() gives it, from four grouped queries
     * whatever the number of months (Keep 0.3, plan decision W5). A month
     * with nothing in it has empty sums.
     *
     * @return array<string, LineSums>
     */
    public function byMonth(string $fromMonth, string $toMonth, ?Whose $whose = null): array
    {
        $found = $this->grouped(Month::first($fromMonth)->format('Y-m-d'), Month::last($toMonth)->format('Y-m-d'), null, $whose, true);
        $months = [];

        foreach (Month::range($fromMonth, $toMonth) as $month) {
            $months[$month] = $found[$month] ?? new LineSums([], Money::zero(), Money::zero());
        }

        return $months;
    }

    /**
     * The sums, by month or all together (key ""), in the database on whole
     * numbers of cents.
     *
     * @return array<string, LineSums>
     */
    private function grouped(string $first, string $last, ?int $accountId, ?Whose $whose, bool $byMonth): array
    {
        $whose ??= Whose::everyone();
        $scope = function (Builder $query, string $prefix = '') use ($first, $last, $accountId, $whose): void {
            $whose->rows($query, $prefix.'account_id');
            $query->whereBetween($prefix.'date', [$first, $last])
                ->whereNull($prefix.'transfer_peer_id')
                ->whereNull($prefix.'investment_activity_id')
                ->when($accountId !== null, fn (Builder $q) => $q->where($prefix.'account_id', $accountId));
        };

        // Whole transactions: those with no split lines.
        $whole = Transaction::query();
        $scope($whole);
        $whole->whereNotExists(fn ($q) => $q->selectRaw('1')->from('transaction_splits')->whereColumn('transaction_splits.transaction_id', 'transactions.id'));

        // Split lines, each in its own category.
        $split = TransactionSplit::query()->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id');
        $scope($split, 'transactions.');

        // The month as text, "2026-10", the same on SQLite, MySQL and MariaDB.
        $month = $byMonth ? 'substr('.$whole->getQuery()->getGrammar()->wrap('transactions.date').', 1, 7)' : "''";
        $grouping = static fn (Builder $q, string $column) => $byMonth ? $q->groupByRaw($month.', '.$column) : $q->groupBy($column);
        $byCategory = [];
        $in = [];
        $out = [];

        foreach ($grouping((clone $whole)->whereNotNull('category_id'), 'category_id')->selectRaw($month.' as month_key, category_id, sum(amount_minor) as total')->get() as $row) {
            $byCategory[(string) $row->month_key][(int) $row->category_id] = Balances::cents($row->total);
        }

        foreach ($grouping((clone $split)->whereNotNull('transaction_splits.category_id'), 'transaction_splits.category_id')->selectRaw($month.' as month_key, transaction_splits.category_id as category_id, sum(transaction_splits.amount_minor) as total')->get() as $row) {
            $key = (string) $row->month_key;
            $id = (int) $row->category_id;
            $byCategory[$key][$id] = ($byCategory[$key][$id] ?? Money::zero())->plus(Balances::cents($row->total));
        }

        $loose = (clone $whole)->whereNull('category_id')
            ->selectRaw($month.' as month_key')
            ->selectRaw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in')
            ->selectRaw('sum(case when amount_minor < 0 then amount_minor else 0 end) as money_out');

        $looseLines = (clone $split)->whereNull('transaction_splits.category_id')
            ->selectRaw($month.' as month_key')
            ->selectRaw('sum(case when transaction_splits.amount_minor > 0 then transaction_splits.amount_minor else 0 end) as money_in')
            ->selectRaw('sum(case when transaction_splits.amount_minor < 0 then transaction_splits.amount_minor else 0 end) as money_out');

        if ($byMonth) {
            $loose->groupByRaw($month);
            $looseLines->groupByRaw($month);
        }

        foreach ([...$loose->get()->all(), ...$looseLines->get()->all()] as $row) {
            $key = (string) $row->month_key;
            $in[$key] = ($in[$key] ?? Money::zero())->plus(Balances::cents($row->money_in));
            $out[$key] = ($out[$key] ?? Money::zero())->plus(Balances::cents($row->money_out));
        }

        $result = [];

        foreach (array_unique([...array_keys($byCategory), ...array_keys($in)]) as $key) {
            $result[(string) $key] = new LineSums($byCategory[$key] ?? [], $in[$key] ?? Money::zero(), ($out[$key] ?? Money::zero())->negated());
        }

        return $result;
    }

    /** The sums for a month ("2026-10"). */
    public function month(string $month, ?int $accountId = null, ?Whose $whose = null): LineSums
    {
        [$first, $last] = Balances::month((int) substr($month, 0, 4), (int) substr($month, 5, 2));

        return $this->sums($first, $last, $accountId, $whose);
    }
}

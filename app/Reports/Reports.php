<?php

namespace App\Reports;

use Anvil\Core\Clock;
use App\Balances\Balances;
use App\Balances\Lines;
use App\Balances\LineSums;
use App\Categories\CategoryKind;
use App\Invest\HoldingsValue;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\People\Whose;
use App\Support\Month;

/**
 * The three reports of Spending › Reports and Home's six months (Keep 0.3,
 * plan decisions W8 and W9), counted as Spending, the budget and Home count:
 * the one summing function (App\Balances\Lines), by month from its grouped
 * queries, so a split line is in its own category, a refund lowers its
 * category and a transfer between your accounts is in neither money in nor
 * money out. Net worth comes from the accounts' balances at each month end,
 * from one grouped query, archived accounts counted up to the day they closed
 * (W3). The month that isn't over is counted to today. Each report counts
 * everyone's accounts, or one Whose choice's (Keep 0.7).
 */
final class Reports
{
    public function __construct(private readonly Lines $lines) {}

    /** Spending by category: every money-out category by month, by group, with what needs a category. */
    public function spending(string $from, string $to, ?Whose $whose = null): SpendingReport
    {
        $months = Month::range($from, $to);
        $sums = $this->lines->byMonth($from, $to, $whose);
        $groups = [];

        foreach ($this->categories() as $category) {
            if ($category->kind !== CategoryKind::Out) {
                continue;
            }

            $cells = [];
            $any = false;

            foreach ($months as $month) {
                $cells[$month] = $sums[$month]->spent($category->id);
                $any = $any || isset($sums[$month]->byCategory[$category->id]);
            }

            if (! $any) {
                continue;
            }

            $name = $category->group->name;
            $groups[$name] ??= ['name' => $name, 'rows' => []];
            $groups[$name]['rows'][] = ['category' => $category, 'cells' => $cells, 'total' => Money::sum($cells)];
        }

        $groups = array_values(array_map(static function (array $group) use ($months): array {
            $cells = [];

            foreach ($months as $month) {
                $cells[$month] = Money::sum(array_map(static fn (array $row): Money => $row['cells'][$month], $group['rows']));
            }

            return $group + ['cells' => $cells, 'total' => Money::sum($cells)];
        }, $groups));

        $needs = [];
        $totals = [];

        foreach ($months as $month) {
            $needs[$month] = $sums[$month]->uncategorizedOut;
            $totals[$month] = $this->out($sums[$month]);
        }

        return new SpendingReport($months, $this->partial($to), $groups, $needs, $totals);
    }

    /** Money in and out by month, with the difference. */
    public function inOut(string $from, string $to, ?Whose $whose = null): InOutReport
    {
        $rows = [];

        foreach ($this->lines->byMonth($from, $to, $whose) as $month => $sums) {
            $in = $this->in($sums);
            $out = $this->out($sums);
            $rows[$month] = ['in' => $in, 'out' => $out, 'net' => $in->minus($out)];
        }

        return new InOutReport($rows, $this->partial($to));
    }

    /**
     * Net worth at each month end (for the month that isn't over, today), by
     * Home's groups, with the change from the month end before.
     */
    public function netWorth(string $from, string $to, ?Whose $whose = null): NetWorthReport
    {
        $whose ??= Whose::everyone();
        $today = Clock::date();
        $day = static fn (string $month): string => min(Month::last($month)->format('Y-m-d'), $today);
        $before = Month::last(Month::previous($from))->format('Y-m-d');
        $last = $day($to);

        // Each account's sum up to the month end before the range (key ""), then by month, in two grouped queries.
        $sums = [];

        foreach ($whose->rows(Transaction::query())->where('date', '<=', $before)->groupBy('account_id')->selectRaw('account_id, sum(amount_minor) as total')->get() as $row) {
            $sums[(int) $row->account_id][''] = Balances::cents($row->total);
        }

        $query = $whose->rows(Transaction::query())->where('date', '>', $before)->where('date', '<=', $last);
        $monthKey = 'substr('.$query->getQuery()->getGrammar()->wrap('date').', 1, 7)';

        foreach ($query->selectRaw('account_id, '.$monthKey.' as month_key, sum(amount_minor) as total')->groupByRaw('account_id, '.$monthKey)->get() as $row) {
            $sums[(int) $row->account_id][(string) $row->month_key] = Balances::cents($row->total);
        }

        $accounts = $whose->accounts(Account::query())->orderBy('id')->get();

        // Keep 0.5 (step 12): the Investments group, an investment account counting as its cash plus its
        // holdings' value at the day, at the latest prices on or before it. The group is a column only
        // once there is an investment account, so a household without one sees 0.3's report unchanged.
        $groups = array_keys(Balances::GROUPS);

        if (! $accounts->contains(fn (Account $a): bool => $a->kind->isInvestment())) {
            $groups = array_values(array_diff($groups, ['Investments']));
            $holdings = [];
        } else {
            $holdings = app(HoldingsValue::class)->byAccountOn([$before, ...array_map($day, Month::range($from, $to))]);
        }

        $points = [$before => $this->worth($accounts, $sums, '', $before, $groups, $holdings[$before] ?? [])];

        foreach (Month::range($from, $to) as $month) {
            $points[$month] = $this->worth($accounts, $sums, $month, $day($month), $groups, $holdings[$day($month)] ?? []);
        }

        $rows = [];
        $previous = $points[$before]['net'];

        foreach (Month::range($from, $to) as $month) {
            $point = $points[$month];
            $rows[$month] = $point + ['change' => $point['net']->minus($previous)];
            $previous = $point['net'];
        }

        return new NetWorthReport($rows, $this->partial($to), $groups);
    }

    /**
     * The accounts' balances at the end of a day, by group, from the running
     * sums: every month key up to and including $month ('' is everything
     * before the range), an investment account's holdings' value added.
     *
     * @param  iterable<Account>  $accounts
     * @param  array<int, array<string, Money>>  $sums
     * @param  list<string>  $labels  the report's groups
     * @param  array<int, Money>  $holdings  each investment account's holdings' value on the day
     * @return array{day: string, groups: array<string, Money>, net: Money}
     */
    private function worth(iterable $accounts, array $sums, string $month, string $day, array $labels, array $holdings): array
    {
        $groups = array_fill_keys($labels, Money::zero());

        foreach ($accounts as $account) {
            if ($day < $account->opening_date->format('Y-m-d') || ! $account->countsOn($day)) {
                continue;
            }

            $balance = $account->openingBalance();

            foreach ($sums[$account->id] ?? [] as $key => $sum) {
                if ($key <= $month) {
                    $balance = $balance->plus($sum);
                }
            }

            if ($account->kind->isInvestment()) {
                $balance = $balance->plus($holdings[$account->id] ?? Money::zero());
            }

            $groups[Balances::groupOf($account->kind)] = $groups[Balances::groupOf($account->kind)]->plus($balance);
        }

        return ['day' => $day, 'groups' => $groups, 'net' => Money::sum($groups)];
    }

    /** A month's money out, as Spending's month adds it up. */
    private function out(LineSums $sums): Money
    {
        $total = $sums->uncategorizedOut;

        foreach ($sums->byCategory as $id => $net) {
            if ($this->kindOf($id) === CategoryKind::Out) {
                $total = $total->plus($net->negated());
            }
        }

        return $total;
    }

    /** A month's money in, as Spending's month adds it up. */
    private function in(LineSums $sums): Money
    {
        $total = $sums->uncategorizedIn;

        foreach ($sums->byCategory as $id => $net) {
            if ($this->kindOf($id) !== CategoryKind::Out) {
                $total = $total->plus($net);
            }
        }

        return $total;
    }

    private function partial(string $to): ?string
    {
        return $to === Month::current() ? $to : null;
    }

    /** @var array<int, Category>|null */
    private ?array $categories = null;

    /** @return array<int, Category> every category, retired ones too, in group order */
    private function categories(): array
    {
        return $this->categories ??= Category::query()
            ->with('group')
            ->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->orderBy('category_groups.position')
            ->orderBy('categories.position')
            ->orderBy('categories.id')
            ->select('categories.*')
            ->get()
            ->keyBy('id')
            ->all();
    }

    private function kindOf(int $categoryId): CategoryKind
    {
        return ($this->categories()[$categoryId] ?? null)?->kind ?? CategoryKind::Out;
    }
}

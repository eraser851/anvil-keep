<?php

namespace Tests\Feature;

use App\Balances\Balances;
use App\Balances\CategoryTotal;
use App\Models\Import;
use App\Models\Transaction;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * The twelve-month fixture (KEEP_0.2_PLAN.md, step 2): the Moreno household
 * from November 2025 to October 2026, built through Keep's services, against
 * the figures HouseholdYear/expectations.php works out without Keep's code.
 * Only what Keep 0.1 can count is asserted here (balances and each month's
 * money in and out by category); the 0.2 figures in expected.json (splits,
 * budgets, envelope mode, recurring items, the bill calendar) become
 * assertions as 0.2 builds them.
 *
 * The year is built once per test, so the checks share one test.
 */
class HouseholdYearTest extends TestCase
{
    use BuildsTheYear;
    use RunsOnEngines;

    public function test_the_year_adds_up_to_the_hand_worked_figures_and_october_is_the_0_1_fixtures(): void
    {
        $this->buildTheYear();
        $expected = $this->yearExpected();
        $balances = app(Balances::class);

        // Every account's balance at the end of each month, and today.
        foreach ($expected['balances'] as $day => $byAccount) {
            foreach ($byAccount as $key => $cents) {
                $this->assertSame($cents, $balances->on($this->accounts[$key], $day)?->minor(), "{$this->accounts[$key]->name} at the end of {$day}");
            }
        }

        // September 30 and today are the 0.1 fixture's balances.
        foreach ($this->household()['accounts'] as $row) {
            $this->assertSame($row['sep30'], $balances->on($this->accounts[$row['key']], '2026-09-30')->minor(), "{$row['name']} on September 30");
            $this->assertSame($row['today'], $balances->on($this->accounts[$row['key']], '2026-10-24')->minor(), "{$row['name']} today");
        }

        // Each month's money in and out by category, as Keep 0.1 counts it.
        foreach ($expected['actuals_today'] as $month => $figures) {
            [$y, $m] = array_map('intval', explode('-', $month));
            $spending = $balances->spendingMonth($y, $m);
            $this->assertSame($this->linesOf($figures['out'], $figures['needs_category_out']), $this->linesFrom($spending->out), "money out in {$month}");
            $this->assertSame($this->linesOf($figures['in'], $figures['needs_category_in']), $this->linesFrom($spending->in), "money in in {$month}");
            $this->assertSame($figures['total_out'], $spending->totalOut->minor(), "total out in {$month}");
            $this->assertSame($figures['total_in'], $spending->totalIn->minor(), "total in in {$month}");
        }

        // October is the 0.1 fixture's October, to the cent.
        $october = $balances->spendingMonth(2026, 10);
        $this->assertSame('$6,424.48', $october->totalIn->format());
        $this->assertSame('$5,152.23', $october->totalOut->format());
        $home = $balances->home('2026-10-24');
        $this->assertSame(['$25,015.48', "\u{2212}\$1,602.97", '$28,428.36', '$16,475.16', '$11,953.20', 2, 4], [$home->cash->format(), $home->credit->format(), $home->own->format(), $home->owe->format(), $home->net->format(), $home->cardsOwed, $home->needCategory]);

        // The fixture's shape: how many transactions each account holds, and each month's.
        foreach ($expected['shape']['transactions_by_account'] as $key => $count) {
            $this->assertSame($count, Transaction::query()->where('account_id', $this->accounts[$key]->id)->count(), "transactions in {$this->accounts[$key]->name}");
        }
        foreach ($expected['shape']['rows_by_month'] as $month => $count) {
            [$first, $last] = Balances::month(...array_map('intval', explode('-', $month)));
            $this->assertSame($count, Transaction::query()->whereBetween('date', [$first, $last])->whereNull('transfer_peer_id')->count(), "transactions in {$month}, transfers left out");
            $this->assertSame($expected['shape']['transfers_by_month'][$month], Transaction::query()->whereBetween('date', [$first, $last])->whereNotNull('transfer_peer_id')->where('amount_minor', '<', 0)->count(), "transfers in {$month}");
        }

        // 33 statement files of the year and the five of 0.1, none undone.
        $this->assertSame(38, Import::query()->whereNull('undone_at')->count());
    }

    /**
     * @param  array<string, int>  $categories
     * @return array<string, int>
     */
    private function linesOf(array $categories, int $needs): array
    {
        if ($needs !== 0) {
            $categories['Needs a category'] = $needs;
        }
        ksort($categories);

        return $categories;
    }

    /**
     * @param  list<CategoryTotal>  $totals
     * @return array<string, int>
     */
    private function linesFrom(array $totals): array
    {
        $lines = [];
        foreach ($totals as $total) {
            $lines[$total->label()] = $total->amount->minor();
        }
        ksort($lines);

        return $lines;
    }
}

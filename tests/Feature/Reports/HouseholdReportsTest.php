<?php

namespace Tests\Feature\Reports;

use App\Balances\Balances;
use App\Budget\BudgetService;
use App\Money\Money;
use App\Reports\Reports;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * Keep 0.3, plan decisions W8 and W9, against the fixture (KEEP_0.3_PLAN.md,
 * "done when": "net worth at each month end" and "the reports' totals equal
 * Spending's and Budget's for the same months"): the three reports and Home's
 * six months, worked out by Keep's own code from grouped queries, against
 * the figures HouseholdStatements/expected.json works out without it; then
 * every month of the twelve tied to Spending's month and to the budget's.
 */
class HouseholdReportsTest extends TestCase
{
    use BuildsTheYear;
    use RunsOnEngines;

    public function test_the_reports_reproduce_the_hand_worked_figures_and_equal_spending_and_the_budget(): void
    {
        $this->buildTheYear();
        // The year's 0.2 plans: October's split and the budgets the ties need.
        $this->addTheYearsPlans();
        $all = json_decode((string) file_get_contents(base_path('tests/Support/HouseholdStatements/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $e = $all['reports'];
        ['from' => $from, 'to' => $to] = $e['range'];
        $reports = app(Reports::class);
        $minor = static fn (array $amounts): array => array_map(static fn (Money $m): int => $m->minor(), $amounts);

        // Spending by category: every cell, the groups, what needs a category, the totals.
        $spending = $reports->spending($from, $to);
        $months = $e['spending_by_category']['months'];
        $this->assertSame($months, $spending->months);
        $this->assertSame('2026-10', $spending->partial);

        $cells = [];
        $categoryTotals = [];
        $groups = [];
        $groupTotals = [];
        foreach ($spending->groups as $group) {
            $groups[$group['name']] = $minor($group['cells']);
            $groupTotals[$group['name']] = $group['total']->minor();
            foreach ($group['rows'] as $row) {
                $cells[$row['category']->label()] = $minor($row['cells']);
                $categoryTotals[$row['category']->label()] = $row['total']->minor();
            }
        }
        $want = array_map(static fn (array $byMonth): array => array_map(static fn (string $m): int => $byMonth[$m] ?? 0, array_combine($months, $months)), $e['spending_by_category']['categories']);
        ksort($want);
        ksort($cells);
        $this->assertSame($want, $cells);
        $wantGroups = $e['spending_by_category']['groups'];
        ksort($wantGroups);
        ksort($groups);
        $this->assertSame($wantGroups, $groups);
        $this->assertSame($e['spending_by_category']['needs_a_category'], $minor($spending->needs));
        $this->assertSame($e['spending_by_category']['totals'], $minor($spending->totals));
        $this->assertSame($e['spending_by_category']['range_total'], $spending->total->minor());
        $wantTotals = $e['spending_by_category']['category_totals'];
        ksort($wantTotals);
        ksort($categoryTotals);
        $this->assertSame($wantTotals, $categoryTotals);
        $wantGroupTotals = $e['spending_by_category']['group_totals'];
        ksort($wantGroupTotals);
        ksort($groupTotals);
        $this->assertSame($wantGroupTotals, $groupTotals);
        $this->assertSame(6863226, $spending->total->minor());

        // Money in and out by month, and over the range.
        $inOut = $reports->inOut($from, $to);
        $this->assertSame($e['money_in_and_out']['months'], array_map(static fn (array $r): array => ['in' => $r['in']->minor(), 'out' => $r['out']->minor(), 'net' => $r['net']->minor()], $inOut->rows));
        $this->assertSame($e['money_in_and_out']['range'], ['in' => $inOut->in->minor(), 'out' => $inOut->out->minor(), 'net' => $inOut->net->minor()]);
        $this->assertSame([8081523, 6863226], [$inOut->in->minor(), $inOut->out->minor()]);

        // Net worth at each month end (October: today, the 24th), by Home's groups, and the change.
        $worth = $reports->netWorth($from, $to);
        $got = [];
        foreach ($worth->rows as $month => $row) {
            $got[$month] = ['day' => $row['day'], 'groups' => $minor($row['groups']), 'net_worth' => $row['net']->minor(), 'change' => $row['change']->minor()];
        }
        $this->assertSame($e['net_worth'], $got);
        $this->assertSame(1195320, $worth->rows['2026-10']['net']->minor());

        // Home's six months.
        $six = $reports->inOut('2026-05', '2026-10');
        $this->assertSame($e['home_six_months'], array_map(static fn (array $r): array => ['in' => $r['in']->minor(), 'out' => $r['out']->minor(), 'net' => $r['net']->minor()], $six->rows));

        // The ties, for all twelve months: Spending's month and the budget's month count the same.
        $balances = app(Balances::class);
        $budget = app(BudgetService::class);
        $budgetFirst = $budget->firstMonth();
        $this->assertSame('2026-01', $budgetFirst);
        $tied = 0;
        foreach ($months as $month) {
            [$y, $m] = array_map('intval', explode('-', $month));
            $page = $balances->spendingMonth($y, $m);
            $this->assertSame($page->totalOut->minor(), $spending->totals[$month]->minor(), "Spending's money out in {$month}");
            $this->assertSame($page->totalOut->minor(), $inOut->rows[$month]['out']->minor(), "money out in {$month}");
            $this->assertSame($page->totalIn->minor(), $inOut->rows[$month]['in']->minor(), "money in in {$month}");

            $view = $budget->month($month);
            $this->assertSame($view->totalOut->minor(), $spending->totals[$month]->minor(), "the budget's money out in {$month}");

            if ($month >= $budgetFirst) {
                $this->assertTrue($view->budgeted, "{$month} has a budget");
                foreach ($view->lines as $line) {
                    $this->assertSame($line->spent->minor(), $cells[$line->category->label()][$month] ?? 0, "{$line->category->label()} in {$month}");
                }
            }
            $tied++;
        }
        $this->assertSame(12, $tied);
    }

    public function test_the_report_pages_show_the_fixtures_totals_and_their_files_hold_them(): void
    {
        $this->buildTheYear();
        $this->addTheYearsPlans();
        $range = ['from' => '2025-11', 'to' => '2026-10'];

        $this->get(route('reports.spending', $range))->assertOk()
            ->assertSee('$68,632.26')->assertSee('$13,777.79')
            ->assertSee('Needs a category')->assertSee('$76.25')->assertSee('Oct*');
        $this->get(route('reports.in-out', $range))->assertOk()->assertSee('$80,815.23')->assertSee('$68,632.26')->assertSee('+$12,182.97');
        $this->get(route('reports.net-worth', $range))->assertOk()->assertSeeInOrder(['Nov 30, 2025', '−$490.75', 'Oct 24, 2026', '$11,953.20']);

        $file = (string) $this->get(route('reports.spending', $range + ['format' => 'csv']))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $lines = explode("\r\n", rtrim(substr($file, 3), "\r\n"));
        $this->assertSame('Group,Category,2025-11,2025-12,2026-01,2026-02,2026-03,2026-04,2026-05,2026-06,2026-07,2026-08,2026-09,2026-10,Total', $lines[0]);
        $this->assertSame('Total,,6466.32,5795.68,5870.43,5576.88,5576.67,5693.48,6031.44,6627.75,5696.69,6131.93,4012.76,5152.23,68632.26', end($lines));

        $file = (string) $this->get(route('reports.in-out', $range + ['format' => 'csv']))->assertOk()->getContent();
        $this->assertStringContainsString("Month,Money in,Money out,Difference\r\n2025-11,6205.34,6466.32,-260.98\r\n", $file);
        $this->assertStringEndsWith("Total,80815.23,68632.26,12182.97\r\n", $file);

        $file = (string) $this->get(route('reports.net-worth', $range + ['format' => 'csv']))->assertOk()->getContent();
        $this->assertStringContainsString("Month end,\"Checking, savings and cash\",Credit cards,Loans,Other,Net worth,Change\r\n2025-11-30,17582.23,-1651.60,-19156.36,2734.98,-490.75,-260.98\r\n", $file);
        $this->assertStringEndsWith("2026-10-24,25015.48,-1602.97,-14872.19,3412.88,11953.20,1272.25\r\n", $file);
    }
}

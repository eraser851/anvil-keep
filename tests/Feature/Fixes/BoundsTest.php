<?php

namespace Tests\Feature\Fixes;

use App\Budget\BudgetService;
use App\Money\Money;
use App\Recurring\Detector;
use App\Support\Month;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.9 (plan decision W5): the months Keep shows run from the
 * first transaction's month to 24 months ahead; any other is "No such
 * month". Detection reads the last 25 months. (That the grouped month totals
 * equal the old ones is shown by the twelve-month household's tests; the
 * timing is in TenYearHouseholdTimingTest.)
 */
class BoundsTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_month_far_away_is_no_such_month(): void
    {
        $fun = $this->starter('Fun › Entertainment');
        $account = $this->account(on: '2026-01-31');
        $this->typed($account, '2026-02-10', '-40.00', 'Cinema', $fun);
        app(BudgetService::class)->setAmounts('2026-02', [$fun->id => Money::of('100')]);
        app(BudgetService::class)->setRollover($fun, true);

        $far = Month::add(Month::of(now()), 25);
        $last = Month::add(Month::of(now()), 24);

        foreach (['2099-01', '9999-12', '2026-01', $far] as $month) {
            $this->get(route('budget', ['month' => $month]))->assertNotFound()->assertSee('No such month');
            $this->get(route('bills.index', ['month' => $month]))->assertNotFound()->assertSee('No such month');
            $this->get(route('budget.category', [$fun, 'month' => $month]))->assertNotFound()->assertSee('No such month');
        }

        foreach (['2026-02', Month::of(now()), $last] as $month) {
            $this->get(route('budget', ['month' => $month]))->assertOk();
            $this->get(route('bills.index', ['month' => $month]))->assertOk();
        }

        // A budget is set up from this month on, whatever has happened before.
        $this->get(route('budget.setup', ['month' => $last]))->assertOk();
        $this->get(route('budget.setup', ['month' => $far]))->assertNotFound();
    }

    public function test_with_no_transactions_this_month_is_shown(): void
    {
        $this->get(route('budget'))->assertOk();
        $this->get(route('budget', ['month' => Month::of(now())]))->assertOk();
        $this->get(route('budget', ['month' => Month::add(Month::of(now()), -1)]))->assertNotFound();
    }

    public function test_detection_reads_the_last_twenty_five_months(): void
    {
        $account = $this->account(on: now()->subMonths(40)->format('Y-m-d'));

        // A gym paid three times, two and a half years ago.
        foreach ([32, 31, 30] as $back) {
            $this->typed($account, now()->subMonths($back)->format('Y-m-d'), '-25.00', 'Old gym');
        }

        $analysis = app(Detector::class)->analyze(now());
        $this->assertNotContains('Old gym', array_column($analysis['not_proposed'], 'payee'));
    }
}

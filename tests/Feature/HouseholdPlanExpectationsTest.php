<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Keep 0.4's fixture extension: its expected figures (HouseholdPlan/
 * expected.json) are what HouseholdPlan/expectations.php works out from
 * plan.json, the year and October, so a change to the data cannot leave them
 * stale. The figures worked out by hand (mockups/keep-0.4/figures/
 * SPOT_CHECKS.md, and the plan's "Fixture additions") guard the script
 * itself: each is written out here as a number, not read from the script.
 */
class HouseholdPlanExpectationsTest extends TestCase
{
    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdPlan/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/HouseholdPlan/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/HouseholdPlan/expected.json')), $json);
    }

    public function test_the_script_agrees_with_the_years_own_figures(): void
    {
        // Every account's balance at each month end and today, each essential category's money
        // out in the gauge's six months, and October's paid bills, against HouseholdYear/expected.json.
        $checks = self::expected()['checks'];

        $this->assertSame(194, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_four_schedules_by_hand(): void
    {
        $s = self::expected()['schedules'];

        // [months to debt-free, debt-free month, total interest, total paid, the monthly amount]
        $this->assertSame([26, '2028-12', 145024, 1998540, 79447], [$s['snowball']['months_to_debt_free'], $s['snowball']['debt_free_month'], $s['snowball']['total_interest'], $s['snowball']['total_paid'], $s['snowball']['budget']]);
        $this->assertSame([26, '2028-12', 141093, 1994609, 79447], [$s['avalanche']['months_to_debt_free'], $s['avalanche']['debt_free_month'], $s['avalanche']['total_interest'], $s['avalanche']['total_paid'], $s['avalanche']['budget']]);
        $this->assertSame([26, '2028-12', 150224, 2003740, 79447], [$s['custom']['months_to_debt_free'], $s['custom']['debt_free_month'], $s['custom']['total_interest'], $s['custom']['total_paid'], $s['custom']['budget']]);
        $this->assertSame([65, '2032-03', 314027, 2167543], [$s['minimums']['months_to_debt_free'], $s['minimums']['debt_free_month'], $s['minimums']['total_interest'], $s['minimums']['total_paid']]);

        // Paid less interest is the starting balances, $18,535.16, in all four.
        foreach ($s as $schedule) {
            $this->assertSame(1853516, $schedule['total_paid'] - $schedule['total_interest']);
        }

        // Owed after each of the first three months (SPOT_CHECKS.md, section 1).
        $this->assertSame([1785258, 1716374], [$s['snowball']['months'][0]['owed_after'], $s['snowball']['months'][1]['owed_after']]);
        $this->assertSame([1785258, 1716841], [$s['custom']['months'][0]['owed_after'], $s['custom']['months'][1]['owed_after']]);
        $this->assertSame([1805258, 1756841], [$s['minimums']['months'][0]['owed_after'], $s['minimums']['months'][1]['owed_after']]);
        // The car loan's first month: $80.43 of interest and $14,563.15 after.
        $this->assertSame([8043, 1456315], [$s['snowball']['months'][0]['debts']['car']['interest'], $s['snowball']['months'][0]['debts']['car']['after']]);
        // The store card in April 2027 in your own order: $15.75 at 26.99%, after $695.75.
        $this->assertSame([1575, 26990, 69575], [$s['custom']['months'][5]['debts']['store']['interest'], $s['custom']['months'][5]['debts']['store']['apr'], $s['custom']['months'][5]['debts']['store']['after']]);
        // No month of the four has minimums above the monthly amount.
        foreach ($s as $schedule) {
            $this->assertSame([], $schedule['over_months']);
        }

        // The sheet-only case: April 2027 pays $68.06, $8.06 above $60.00; 13 months marked.
        $over = self::expected()['alt']['minimums_over'];
        $this->assertSame([6000, '2027-04', 6806, 806], [$over['budget'], $over['over_months'][0]['month'], $over['over_months'][0]['minimums'], $over['over_months'][0]['over_by']]);
        $this->assertCount(13, $over['over_months']);
        $this->assertSame('never', self::expected()['alt']['never']['stop']['kind']);
    }

    public function test_the_gauge_goals_cash_flow_and_tracking_by_hand(): void
    {
        $e = self::expected();

        // The gauge: April to September 2026, $27,557.66, $4,592.94 a month, 1.7 months; 4 months is $18,371.76.
        $this->assertSame(['2026-04', '2026-09', 2755766, 459294, '1.7', 1837176], [$e['gauge']['months'][0], $e['gauge']['months'][5], $e['gauge']['sum'], $e['gauge']['average'], $e['gauge']['months_covered'], $e['gauge']['target_amount']]);
        $this->assertSame([800512, 374057, '2.6', 449447, '1.7'], [$e['gauge']['emergency_money'], $e['gauge']['rows'][5]['essential'], $e['gauge']['typed']['months'], $e['gauge']['from_budget']['monthly'], $e['gauge']['from_budget']['months']]);

        // Goals on October 24.
        $goals = array_column($e['goals'], null, 'key');
        $this->assertSame([120000, 80, 1, 30000, 13333], [$goals['trip']['saved'], $goals['trip']['percent'], $goals['trip']['months_left'], $goals['trip']['needed'], $goals['trip']['pace']['per_month']]);
        $this->assertSame([51244, 28, 5, 25752, 10000, 13], [$goals['laptop']['saved'], $goals['laptop']['percent'], $goals['laptop']['months_left'], $goals['laptop']['needed'], $goals['laptop']['pace']['per_month'], $goals['laptop']['pace']['about_months']]);
        $this->assertSame([700000, true, 200000], [$goals['car']['saved'], $goals['car']['date_passed'], $goals['car']['still_to_save']]);
        $this->assertSame([150000, 100, true], [$e['goal_trip_reached']['saved'], $e['goal_trip_reached']['percent'], $e['goal_trip_reached']['reached_offered']]);
        // Joint Savings short by $250.00 on July 31; over-earmarked from July 20 to August 19.
        $this->assertSame([25000, '2026-07-20', '2026-08-19', 31], [$e['over']['month_ends'][6]['over'], $e['over']['days'][0]['date'], $e['over']['days'][count($e['over']['days']) - 1]['date'], count($e['over']['days'])]);

        // Cash flow from October 24.
        $chk = $e['cashflow']['d90']['accounts']['chk'];
        $cash = $e['cashflow']['d30']['accounts']['cash'];
        $this->assertSame([421836, -394462, 88, 410653, 406270, 376711], [$chk['start'], $chk['everyday']['total'], $chk['everyday']['count'], $chk['days'][0]['end'], $chk['days'][1]['end'], $chk['days'][2]['end']]);
        foreach (['d30', 'd60', 'd90'] as $h) {
            $this->assertSame(['2026-11-11', 351821], [$e['cashflow'][$h]['accounts']['chk']['low']['date'], $e['cashflow'][$h]['accounts']['chk']['low']['balance']]);
            $this->assertNull($e['cashflow'][$h]['accounts']['chk']['warning']);
        }
        $this->assertSame([-36550, '2026-11-22', 2423, 'everyday spending'], [$cash['everyday']['total'], $cash['warning']['date'], $cash['warning']['balance'], $cash['warning']['cause']]);
        $this->assertSame(['2027-01-22', -22350], [$e['cashflow']['d90']['accounts']['cash']['low']['date'], $e['cashflow']['d90']['accounts']['cash']['low']['balance']]);
        $this->assertNull($e['cashflow']['d30_cash_warning_off']['accounts']['cash']['warning']);

        // Tracking, October and November 2026.
        $rows = [];
        foreach ($e['tracking']['rows'] as $r) {
            $rows[$r['month'].' '.$r['debt']] = $r;
        }
        $this->assertSame([81986, 46500, 129609], [$rows['2026-10 visa']['behind_by'], $rows['2026-10 visa']['paid_against_planned'], $rows['2026-10 visa']['new_spending']]);
        $this->assertSame([10765, 17840], [$rows['2026-10 mc']['ahead_by'], $rows['2026-10 mc']['paid_against_planned']]);
        $this->assertSame([8254, 0], [$rows['2026-10 car']['ahead_by'], $rows['2026-10 car']['paid_against_planned']]);
        $this->assertSame([115471, -5470, 166156, 50685], [$rows['2026-11 visa']['behind_by'], $rows['2026-11 visa']['paid_against_planned'], $rows['2026-11 visa']['actual_balance'], $rows['2026-11 visa']['planned_balance']]);
        $this->assertSame([4614, -11031], [$rows['2026-11 mc']['behind_by'], $rows['2026-11 mc']['paid_against_planned']]);
        $this->assertSame([624, -16966], [$rows['2026-11 car']['behind_by'], $e['tracking']['statement']['difference']]);
        $this->assertSame([['date' => '2026-11-19', 'amount' => 4000, 'payee' => 'STATEMENT CREDIT']], $rows['2026-11 visa']['credits_not_counted']);
    }
}

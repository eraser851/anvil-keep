<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The twelve-month fixture's expected figures (HouseholdYear/expected.json)
 * are what HouseholdYear/expectations.php works out from year.json and
 * HouseholdRows.php, so a change to the rows cannot leave them stale.
 * Spot checks of figures worked out by hand guard the script itself.
 */
class HouseholdYearExpectationsTest extends TestCase
{
    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/HouseholdYear/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/HouseholdYear/expected.json')), $json);
    }

    public function test_figures_worked_out_by_hand(): void
    {
        $e = json_decode((string) file_get_contents(base_path('tests/Support/HouseholdYear/expected.json')), true, 512, JSON_THROW_ON_ERROR);

        // October's groceries, as 0.1 counts them, and with Costco's kettle split off to Household (0.2).
        $this->assertSame(77780, $e['actuals_today']['2026-10']['out']['Food › Groceries']);
        $this->assertSame(77780 - 4499, $e['actuals']['2026-10']['out']['Food › Groceries']);
        $this->assertSame(10540 + 4499, $e['actuals']['2026-10']['out']['Shopping › Household']);

        // October's budget for groceries: $950.00 (raised in May), no rollover: $217.19 left.
        $groceries = $e['budget']['2026-10']['categories']['Food › Groceries'];
        $this->assertSame([95000, 0, 73281, 21719], [$groceries['budgeted'], $groceries['carried_in'], $groceries['actual'], $groceries['left']]);

        // February: the boots went back, so Clothing's money out is minus $89.95.
        $this->assertSame(-8995, $e['actuals']['2026-02']['out']['Shopping › Clothing']);

        // Subscriptions: 15.49x12 + 11.99x12 + 2.99x12 + 68.00x12 + 9.99x12 + 24.99x4 + 139.00 = $1,540.48 a year.
        $this->assertSame(18588 + 14388 + 3588 + 81600 + 11988 + 9996 + 13900, $e['subscriptions']['yearly_total']);
        $this->assertSame(154048, $e['subscriptions']['yearly_total']);
        $this->assertSame(12837, $e['subscriptions']['monthly_total']);

        // PG&E: about the average of August, September and October, (118.85 + 109.31 + 112.07) / 3 = $113.41.
        $pge = collect($e['detection']['proposals'])->firstWhere('payee', 'PG&E');
        $this->assertSame([-11341, true, '2026-11-06'], [$pge['amount'], $pge['about'], $pge['next']]);

        // The paycheck: every two weeks, $3,184.22 since April 2, next on October 29.
        $pay = collect($e['detection']['proposals'])->firstWhere('payee', 'Brightline Logistics');
        $this->assertSame(['every-two-weeks', 318422, '2026-10-29', 309148], [$pay['rhythm'], $pay['amount'], $pay['next'], $pay['price_change']['from']]);

        // Envelope mode in February: every dollar assigned.
        $this->assertSame(0, $e['envelope']['2026-02']['to_assign']);
    }
}

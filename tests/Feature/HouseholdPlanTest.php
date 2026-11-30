<?php

namespace Tests\Feature;

use App\Balances\Balances;
use App\Money\Money;
use App\Plan\Debt\Debt;
use App\Plan\Debt\Order;
use App\Plan\Debt\Schedule;
use App\Plan\Debt\ScheduleMonth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4's fixture extension built into Keep (tests/Support/BuildsThePlan):
 * the year and its 0.2 parts through Keep's services, then the extension in
 * 0.4's tables. Checked against HouseholdPlan/expected.json, which is worked
 * out without Keep's code:
 *
 * - the year's figures are unchanged (every balance at every month end and
 *   today is still HouseholdYear/expected.json's), and the two new debts
 *   open on October 1 with nothing else changing;
 * - every account's balance on October 24 is the script's;
 * - the extension's rows are in the new tables as plan.json describes;
 * - the planner's four schedules, worked from Keep's own balances and the
 *   stored terms, and the tracked plan from its stored snapshot, are the
 *   script's, month by month.
 *
 * The year is built once per test, so the checks share one test.
 */
class HouseholdPlanTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    public function test_the_extension_on_top_of_the_year_is_the_scripts(): void
    {
        $this->buildThePlan();
        $expected = $this->planExpected();
        $balances = app(Balances::class);

        // The year is unchanged.
        foreach ($this->yearExpected()['balances'] as $day => $byAccount) {
            foreach ($byAccount as $key => $cents) {
                $this->assertSame($cents, $balances->on($this->accounts[$key], $day)?->minor(), "{$this->accounts[$key]->name} at the end of {$day}");
            }
        }

        // Every account on October 24, the two new debts with them; neither has a transaction.
        foreach ($expected['balances_today'] as $key => $cents) {
            $this->assertSame($cents, $balances->on($this->accounts[$key], '2026-10-24')?->minor(), "{$this->accounts[$key]->name} today");
        }
        foreach (['rosa', 'store'] as $key) {
            $this->assertSame(0, DB::table('transactions')->where('account_id', $this->accounts[$key]->id)->count());
            $this->assertNull($balances->on($this->accounts[$key], '2026-09-30'));
        }

        // The extension's rows.
        $this->assertSame(5, DB::table('debt_terms')->count());
        $this->assertSame(['Emergency fund', 'San Diego trip', 'Next car', 'New laptop'], DB::table('goals')->orderBy('position')->pluck('name')->all());
        $this->assertSame(10, DB::table('goal_entries')->count());
        // The four linked entries name the transfer into Joint Savings.
        $linked = DB::table('goal_entries')->join('transactions', 'transactions.id', '=', 'goal_entries.transaction_id')->get(['transactions.account_id', 'transactions.amount_minor', 'goal_entries.date']);
        $this->assertCount(4, $linked);
        foreach ($linked as $row) {
            $this->assertSame($this->accounts['sav']->id, (int) $row->account_id);
        }
        $this->assertSame(13, DB::table('categories')->where('essential', true)->count());
        $this->assertSame([25000, 2500], [(int) DB::table('accounts')->where('id', $this->accounts['chk']->id)->value('cushion_minor'), (int) DB::table('accounts')->where('id', $this->accounts['cash']->id)->value('cushion_minor')]);
        $this->assertSame(1, DB::table('accounts')->where('low_balance_warning', true)->count());
        $this->assertSame('2026-12-31', substr((string) DB::table('recurring_items')->where('name', 'Riverside Piano Studio')->value('ends_on'), 0, 10));
        $this->assertSame(1, DB::table('recurring_occurrences')->whereNotNull('skipped_at')->count());
        $this->assertSame([-21200], DB::table('planned_items')->pluck('amount_minor')->map(static fn ($v): int => (int) $v)->all());

        // The four schedules from Keep's own balances on October 24 and the stored terms.
        $five = $this->planDebts(['visa', 'mc', 'car', 'rosa', 'store'], '2026-10-24');
        $custom = $this->planDebts($this->planData['debt_plans']['custom_order'], '2026-10-24');
        $extra = Money::ofMinor($this->planData['debt_plans']['extra']);
        $schedules = [
            'snowball' => Schedule::of($five, Order::Snowball, $extra, '2026-10-24'),
            'avalanche' => Schedule::of($five, Order::Avalanche, $extra, '2026-10-24'),
            'custom' => Schedule::of($custom, Order::Custom, $extra, '2026-10-24'),
            'minimums' => Schedule::minimumsOnly($five, '2026-10-24'),
        ];
        foreach ($schedules as $name => $s) {
            $this->assertSame($this->summary($expected['schedules'][$name]), $this->summaryOf($s), $name);
        }

        // The tracked plan, from its stored snapshot.
        $plan = DB::table('debt_plans')->first();
        $debts = DB::table('debt_plan_debts')->where('debt_plan_id', $plan->id)->orderBy('position')->get()
            ->map(fn (object $row): Debt => new Debt(array_search((int) $row->account_id, array_map(static fn ($a): int => $a->id, $this->accounts), true), '', Money::ofMinor((int) $row->start_balance_minor), self::termsFromRow((array) $row)))
            ->all();
        $tracked = Schedule::of($debts, Order::Custom, Money::ofMinor((int) $plan->extra_minor), substr((string) $plan->starts_on, 0, 10));
        $this->assertSame((int) $plan->budget_minor, $tracked->budget->minor());
        $this->assertSame($this->summary($expected['tracking']['plan']), $this->summaryOf($tracked));
    }

    /** A schedule's order, totals and each month's owed balances, from expected.json. */
    private function summary(array $e): array
    {
        return [
            'order' => $e['order'], 'budget' => $e['budget'], 'months' => $e['months_to_debt_free'], 'free' => $e['debt_free_month'], 'interest' => $e['total_interest'], 'paid' => $e['total_paid'],
            'owed' => array_map(static fn (array $m): array => [$m['month'], array_map(static fn (array $d): array => [$d['interest'], $d['payment'], $d['after']], $m['debts'])], $e['months']),
        ];
    }

    private function summaryOf(Schedule $s): array
    {
        return [
            'order' => $s->order(), 'budget' => $s->budget->minor(), 'months' => $s->monthsToDebtFree(), 'free' => $s->debtFreeMonth(), 'interest' => $s->totalInterest->minor(), 'paid' => $s->totalPaid->minor(),
            'owed' => array_map(static fn (ScheduleMonth $m): array => [$m->month, array_map(static fn ($l): array => [$l->interest->minor(), $l->payment->minor(), $l->after->minor()], $m->lines)], $s->months),
        ];
    }
}

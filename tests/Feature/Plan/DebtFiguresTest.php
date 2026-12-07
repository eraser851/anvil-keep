<?php

namespace Tests\Feature\Plan;

use App\History\Action;
use App\Models\DebtPlan;
use App\Models\HistoryEntry;
use App\Models\Transaction;
use App\Money\Money;
use App\Plan\Debt\Planner;
use App\Plan\Debt\Schedule;
use App\Plan\Debt\ScheduleMonth;
use App\Plan\Debt\StatementBalance;
use App\Plan\Debt\Tracking;
use App\Plan\Debt\TrackingRow;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 9: the debt planner on Keep's own data, worked out by Keep's
 * code from the fixture built through its services (tests/Support/
 * BuildsThePlan), against HouseholdPlan/expected.json, which is worked out
 * without Keep's code, to the cent:
 *
 * - the four schedules from October 24 as the planner's draft works them out
 *   from the form's choices (the debts owed today, their stored terms, $200.00
 *   extra, your own order moved with the buttons): every month and debt;
 * - two kept plans the fixture never reaches on its own, from a snapshot
 *   (minimums above the fixed amount in a later month; never paid off);
 * - the tracked plan started September 30, with the thirteenth month's rows:
 *   "Update to the statement's balance" on the car loan, and planned against
 *   actual for October and November, every figure.
 */
class DebtFiguresTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    public function test_the_planner_and_tracking_are_the_scripts_to_the_cent(): void
    {
        $this->buildThePlan();
        $expected = $this->planExpected();
        $planner = app(Planner::class);
        $keyOf = array_flip(array_map(static fn ($a): int => $a->id, $this->accounts));

        // The debts owed today, oldest account first, each with its terms.
        $owed = $planner->owedToday('2026-10-24');
        $this->assertSame(['visa', 'mc', 'car', 'rosa', 'store'], array_map(static fn (array $c): string => $keyOf[$c['account']->id], $owed));
        foreach ($owed as $c) {
            $this->assertSame(-$expected['balances_today'][$keyOf[$c['account']->id]], $c['owed']->minor());
            $this->assertNotNull($c['terms']);
        }

        // The draft: all five, $200.00 extra; your own order reached with the buttons.
        $dp = $this->planData['debt_plans'];
        $id = fn (string $key): int => $this->accounts[$key]->id;
        $own = array_map($id, ['visa', 'rosa', 'store', 'mc', 'car']);
        $draft = $planner->draft(['shown' => 1, 'starts_on' => $dp['start'], 'extra' => '200.00', 'debts' => array_map($id, ['visa', 'mc', 'car', 'rosa', 'store']), 'order' => 'snowball', 'own' => $own, 'move' => 'up-'.$id('rosa')], '2026-10-24');
        $this->assertSame([], $draft->errors);
        $this->assertSame(array_map($id, $dp['custom_order']), $draft->own, 'Aunt Rosa moved up one place');
        $this->assertSame('custom', $draft->order->value, 'moving a debt chooses your own order');

        foreach (['snowball', 'avalanche', 'custom', 'minimums'] as $name) {
            $this->assertSchedule($expected['schedules'][$name], $draft->schedules[$name], $keyOf, $name);
        }

        // A kept plan from a snapshot: the store card alone as if it owed $2,400.00, $30.00 extra.
        $over = $this->keptPlan('store', 240000, 3000, null);
        $this->assertSchedule($expected['alt']['minimums_over'], $planner->scheduleOf($over), $keyOf, 'minimums_over');
        $this->assertSame(
            array_map(static fn (array $m): array => [$m['month'], $m['minimums'], $m['over_by']], $expected['alt']['minimums_over']['over_months']),
            array_map(static fn (ScheduleMonth $m): array => [$m->month, $m->minimums->minor(), $m->overBy->minor()], $planner->scheduleOf($over)->markedMonths()),
        );

        // Never paid off: the Visa alone, its minimum typed as a fixed $20.00, no extra.
        $never = $this->keptPlan('visa', 128457, 0, ['minimum_rule' => 'fixed', 'minimum_minor' => 2000, 'minimum_percent_milli' => null, 'minimum_floor_minor' => null]);
        $s = $planner->scheduleOf($never);
        $this->assertSchedule($expected['alt']['never'], $s, $keyOf, 'never');
        $this->assertSame(Schedule::STOPPED_NOT_FALLING, $s->stopReason);
        $this->assertSame($expected['alt']['never']['stop']['month'], $s->months[count($s->months) - 1]->month);

        // The tracked plan from September 30: on October 24 its first month hasn't ended.
        $plan = DebtPlan::query()->where('strategy', 'snowball')->where('starts_on', '2026-09-30')->sole();
        $schedule = $planner->scheduleOf($plan);
        $this->assertSchedule($expected['tracking']['plan'], $schedule, $keyOf, 'tracked');
        $tracking = app(Tracking::class);
        $this->assertSame(['first' => '2026-10', 'months' => []], $tracking->of($plan, $schedule, '2026-10-24'));

        // The thirteenth month, and on December 1 the statement's balance on the car loan.
        $this->addTheThirteenthMonth(false);
        $sb = $expected['tracking']['statement'];
        $preview = app(StatementBalance::class)->preview($this->accounts['car'], Money::ofMinor(-$sb['lender']), $sb['date']);
        $this->assertSame([$sb['keep_before'], $sb['lender'], $sb['difference']], [$preview['keep']->minor(), $preview['lender']->minor(), $preview['difference']->minor()]);

        // On November 1 (before the statement): October only; the car loan ahead by a month's interest.
        $october = $tracking->of($plan, $schedule, '2026-11-01');
        $this->assertCount(1, $october['months']);
        $car = array_values(array_filter($october['months'][0]['rows'], fn (TrackingRow $r): bool => $r->account->id === $this->accounts['car']->id))[0];
        $this->assertTrue($car->interestNotRecorded());
        $this->assertSame(8254, $car->aheadBy()->minor());

        $added = app(StatementBalance::class)->add($this->accounts['car'], Money::ofMinor(-$sb['lender']), $sb['date']);
        $row = array_values(array_filter($expected['tracking']['m13'], static fn (array $r): bool => ($r['typed_by_you'] ?? false) === true))[0];
        $this->assertSame([$row['date'], $row['amount'], $row['category'], StatementBalance::PAYEE, Transaction::TYPED], [$added->date->format('Y-m-d'), $added->amount_minor, $added->category->label(), $added->payee, $added->source]);
        $history = HistoryEntry::query()->where('subject_type', 'transaction')->where('subject_id', $added->id)->sole();
        $this->assertSame(Action::TRANSACTION_ADDED, $history->action);
        $this->assertSame(auth()->id(), $history->user_id, 'made by you');
        $this->assertSame(['-14652.38', '-14482.72'], [$history->new_values['statement_balance'], $history->new_values['keep_balance']]);

        // Planned against actual, October and November, every figure.
        $tracked = $tracking->of($plan, $schedule, '2026-12-01');
        $this->assertSame(['2026-10', '2026-11'], array_column($tracked['months'], 'month'));
        $got = [];
        foreach ($tracked['months'] as $m) {
            foreach ($m['rows'] as $r) {
                $got[$m['month'].' '.$keyOf[$r->account->id]] = [
                    'paid_against_planned' => $r->paidAgainstPlanned()->minor(),
                    'planned_payment' => $r->plannedPayment->minor(),
                    'planned_minimum' => $r->plannedMinimum->minor(),
                    'actual_payment' => $r->actualPayment->minor(),
                    'planned_balance' => $r->plannedBalance->minor(),
                    'actual_balance' => $r->actualBalance->minor(),
                    'ahead_by' => $r->aheadBy()->minor(),
                    'behind_by' => $r->behindBy()->minor(),
                    'new_spending' => $r->newSpending->minor(),
                    'credits_not_counted' => array_map(static fn (Transaction $t): array => ['date' => $t->date->format('Y-m-d'), 'amount' => $t->amount_minor, 'payee' => $t->payee], $r->credits),
                    'interest_rows' => $r->interestRecorded()->minor(),
                    'payments' => array_map(static fn (Transaction $t): array => ['date' => $t->date->format('Y-m-d'), 'amount' => $t->amount_minor], $r->payments),
                ];
            }
        }
        $want = [];
        foreach ($expected['tracking']['rows'] as $r) {
            $want[$r['month'].' '.$r['debt']] = array_diff_key($r, ['month' => true, 'debt' => true]);
        }
        ksort($got);
        ksort($want);
        $this->assertSame($want, $got);
    }

    /**
     * A kept plan of one debt, from a snapshot: its stored terms, a start
     * balance and terms changed as given.
     *
     * @param  array<string, mixed>|null  $terms
     */
    private function keptPlan(string $key, int $owed, int $extra, ?array $terms): DebtPlan
    {
        $row = (array) DB::table('debt_terms')->where('account_id', $this->accounts[$key]->id)->first();
        $columns = array_diff_key($row, ['id' => true, 'account_id' => true, 'created_at' => true, 'updated_at' => true]);
        $plan = DebtPlan::query()->create(['name' => 'Snowball from October 24, 2026', 'strategy' => 'snowball', 'extra_minor' => $extra, 'budget_minor' => 0, 'starts_on' => '2026-10-24', 'status' => DebtPlan::ARCHIVED]);
        DB::table('debt_plan_debts')->insert(['debt_plan_id' => $plan->id, 'account_id' => $this->accounts[$key]->id, 'position' => 1, 'start_balance_minor' => $owed, ...$columns, ...($terms ?? []), 'created_at' => now(), 'updated_at' => now()]);
        $plan->budget_minor = app(Planner::class)->scheduleOf($plan)->budget->minor();
        $plan->save();

        return $plan;
    }

    /** A schedule against expected.json's: its order, totals, payoff months and every month and debt. */
    private function assertSchedule(array $e, Schedule $s, array $keyOf, string $name): void
    {
        $key = static fn (int|string $k): string => $keyOf[(int) $k];
        $this->assertSame($e['order'], array_map($key, $s->order()), "{$name}: the order");
        $this->assertSame([$e['budget'], $e['months_to_debt_free'], $e['debt_free_month'], $e['total_interest'], $e['total_paid']], [$s->budget->minor(), $s->monthsToDebtFree(), $s->debtFreeMonth(), $s->totalInterest->minor(), $s->totalPaid->minor()], "{$name}: the totals");
        $this->assertSame($e['payoff'], array_combine(array_map($key, array_keys($s->payoff)), array_values($s->payoff)) ?: [], "{$name}: the payoff months");
        $this->assertCount(count($e['months']), $s->months, "{$name}: the months");

        foreach ($e['months'] as $i => $em) {
            $m = $s->months[$i];
            $this->assertSame(
                [$em['month'], $em['interest'], $em['payment'], $em['owed_after'], $em['budget'], $em['minimums'], $em['unspent'], $em['over_by']],
                [$m->month, $m->interest->minor(), $m->payment->minor(), $m->owedAfter->minor(), $m->budget->minor(), $m->minimums->minor(), $m->unspent->minor(), $m->overBy->minor()],
                "{$name}: {$em['month']}",
            );
            $lines = [];
            foreach ($m->lines as $k => $l) {
                $lines[$key($k)] = ['carried_in' => $l->carriedIn->minor(), 'interest' => $l->interest->minor(), 'apr' => $l->aprMilli, 'promo' => $l->promotional, 'minimum' => $l->minimum->minor(), 'payment' => $l->payment->minor(), 'after' => $l->after->minor()];
            }
            $this->assertSame(array_map(static fn (array $d): array => array_diff_key($d, ['exact' => true]), $em['debts']), $lines, "{$name}: {$em['month']}, each debt");
        }
    }
}

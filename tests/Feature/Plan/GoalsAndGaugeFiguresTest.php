<?php

namespace Tests\Feature\Plan;

use App\Models\Goal;
use App\Money\Money;
use App\Plan\Gauge\Gauge;
use App\Plan\Gauge\GaugeFigures;
use App\Plan\Goals\GoalFigures;
use App\Plan\Goals\Goals;
use App\Plan\Goals\GoalService;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 7: goals and the emergency-fund gauge, worked out by Keep's
 * own code from the fixture built through its services (the year and the
 * 0.4 extension, tests/Support/BuildsThePlan), against
 * HouseholdPlan/expected.json, which is worked out without Keep's code, to
 * the cent:
 *
 * - each goal's saved, target, left, percentage, the amount needed a month,
 *   the pace and saved at each month end, on October 24; Next car on July 31
 *   (over-earmarked) and San Diego trip on November 4 (reached);
 * - every day Joint Savings was over-earmarked, and each month end;
 * - the gauge's six months (each essential category, the loan payments),
 *   their average, the months covered, the target; the typed figure and the
 *   budget as the source.
 *
 * The year is built once, so the checks share one test.
 */
class GoalsAndGaugeFiguresTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    public function test_goals_and_the_gauge_are_the_scripts_to_the_cent(): void
    {
        $this->buildThePlan();
        $expected = $this->planExpected();
        $goals = app(Goals::class);
        $gauge = app(Gauge::class);

        // The gauge, from the history (the default source).
        $g = $gauge->figures('2026-10-24');
        $this->assertSame(GaugeFigures::READY, $g->state);
        $this->assertSame('history', $g->source);
        $this->assertSame(6, $g->historyMonths);
        $this->assertSame($expected['gauge']['months'], array_column($g->rows, 'month'));

        foreach ($expected['gauge']['rows'] as $i => $row) {
            $got = $g->rows[$i];
            $byLabel = [];

            foreach ($row['categories'] as $label => $cents) {
                $byLabel[$label] = $got['categories'][$this->category($label)->id]->minor();
            }

            $this->assertSame($row['categories'], $byLabel, "{$row['month']}: each essential category");
            $this->assertCount(count($row['categories']), $got['categories'], "{$row['month']}: no other category");
            $this->assertSame($row['categories_total'], Money::sum($got['categories'])->minor(), "{$row['month']}: the categories");
            $this->assertSame($row['loan_transfers'], $got['loans']->minor(), "{$row['month']}: the loan payments");
            $this->assertSame(
                array_map(static fn (array $r): array => [$r['date'], $r['amount'], $r['item']], $row['loan_rows']),
                array_map(static fn (array $r): array => [$r['date'], $r['amount']->minor(), $r['item']], $got['loan_rows']),
                "{$row['month']}: the loan payments' rows",
            );
            $this->assertSame($row['essential'], $got['essential']->minor(), "{$row['month']}: essential");
        }

        $this->assertSame($expected['gauge']['sum'], $g->sum->minor());
        $this->assertSame($expected['gauge']['average'], $g->monthly->minor());
        $this->assertSame($expected['gauge']['emergency_money'], $g->money->minor());
        $this->assertSame($expected['gauge']['months_covered_tenths'], $g->tenths);
        $this->assertSame($expected['gauge']['months_covered'], $g->months());
        $this->assertSame($expected['gauge']['target_months'], $g->targetMonths);
        $this->assertSame($expected['gauge']['target_amount'], $g->targetAmount->minor());
        $this->assertSame($expected['gauge']['short_of_target'], $g->toTarget()->minor());
        $this->assertTrue($g->belowTarget());

        // The budget as the source: October's budget in the essential categories plus the car payment
        // (the family loan's item starts in November).
        $this->assertSame($expected['gauge']['from_budget']['monthly'], $g->budgetMonthly->minor());

        // Each goal on October 24.
        $byName = Goal::query()->get()->keyBy('name');

        foreach ($expected['goals'] as $e) {
            $goal = $byName[$e['name']];
            $f = $goals->figures($goal, '2026-10-24', $g->monthly);
            $this->assertSame($this->expectedFigures($e), $this->figuresOf($f), $e['name']);
        }

        // Next car on July 31, when Joint Savings was over-earmarked.
        $car = $goals->figures($byName['Next car'], '2026-07-31');
        $this->assertSame($this->expectedFigures($expected['goal_car_jul31']), $this->figuresOf($car), 'Next car on July 31');

        // Every day Joint Savings held less than its earmarks, and each month end.
        $sav = $this->accounts['sav'];
        $short = $goals->shortDays($sav, '2026-01-01', '2026-10-24');
        $this->assertSame(
            array_map(static fn (array $d): array => [$d['date'], $d['short']], $expected['over']['days']),
            array_map(static fn (string $day, Money $m): array => [$day, $m->minor()], array_keys($short), array_values($short)),
        );

        foreach ($expected['over']['month_ends'] as $m) {
            $e = $goals->earmarks($sav, $m['date']);
            $per = [];

            foreach ($e['per'] as $p) {
                $per[$p['goal']->name] = $p['amount']->minor();
            }

            $this->assertSame([$m['balance'], $m['earmarks'], $m['over'], $m['per']['trip'], $m['per']['car']], [$e['balance']->minor(), $e['earmarks']->minor(), $e['short']->minor(), $per['San Diego trip'], $per['Next car']], $m['date']);
        }

        $today = $goals->earmarks($sav, '2026-10-24');
        $this->assertSame([$expected['over']['today']['balance'], $expected['over']['today']['earmarks'], $expected['over']['today']['free']], [$today['balance']->minor(), $today['earmarks']->minor(), $today['free']->minor()]);

        // A typed figure: $3,000.00 a month gives 2.6 months, and is what the target is worked from.
        $gauge->saveSettings('typed', Money::ofMinor($this->planData['gauge_typed_figure']), 4);
        $typed = $gauge->figures('2026-10-24');
        $this->assertSame('typed', $typed->source);
        $this->assertSame($expected['gauge']['typed']['monthly'], $typed->monthly->minor());
        $this->assertSame($expected['gauge']['typed']['months'], $typed->months());
        $this->assertSame(1200000, $typed->targetAmount->minor());
        $this->assertSame($expected['gauge']['average'], $typed->historyMonthly->minor(), 'the history figure is still shown beside a typed one');

        // The budget as the source.
        $gauge->saveSettings('budget', null, 4);
        $budget = $gauge->figures('2026-10-24');
        $this->assertSame($expected['gauge']['from_budget']['monthly'], $budget->monthly->minor());
        $this->assertSame($expected['gauge']['from_budget']['months'], $budget->months());

        // No target: months covered only (there is no default).
        $gauge->saveSettings('history', null, null);
        $none = $gauge->figures('2026-10-24');
        $this->assertNull($none->targetMonths);
        $this->assertNull($none->targetAmount);
        $this->assertNull($none->belowTarget());
        $this->assertSame('1.7', $none->months());

        // San Diego trip on November 4, with the thirteenth month's entry: reached is offered, never set.
        $trip = $byName['San Diego trip'];
        $m13 = $this->planData['goals'][1]['thirteenth_month_entries'][0];
        app(GoalService::class)->addEntry($trip, $m13['date'], Money::ofMinor($m13['amount']), $m13['memo']);
        $reached = $goals->figures($trip->refresh(), '2026-11-04');
        $this->assertSame($this->expectedFigures($expected['goal_trip_reached']), $this->figuresOf($reached), 'San Diego trip on November 4');
        $this->assertSame(Goal::ACTIVE, $trip->refresh()->status);
    }

    /** The figures expected.json gives a goal, in the shape figuresOf() makes. */
    private function expectedFigures(array $e): array
    {
        return [
            'saved' => $e['saved'], 'target' => $e['target'], 'left' => $e['left'], 'percent' => $e['percent'], 'reached_offered' => $e['reached_offered'],
            'months_left' => $e['months_left'] ?? null, 'needed' => $e['needed'] ?? null, 'date_passed' => $e['date_passed'] ?? false, 'still_to_save' => isset($e['date_passed']) ? $e['still_to_save'] : null,
            'pace' => [$e['pace']['months'], $e['pace']['from'], $e['pace']['to'], $e['pace']['change'], $e['pace']['per_month'], $e['pace']['about_months'] ?? null, $e['pace']['none'] ?? false],
            'series' => array_map(static fn (array $s): array => [$s['date'], $s['saved'], $s['today'] ?? false], $e['series']),
        ];
    }

    private function figuresOf(GoalFigures $f): array
    {
        return [
            'saved' => $f->saved->minor(), 'target' => $f->target?->minor(), 'left' => $f->left?->minor(), 'percent' => $f->percent, 'reached_offered' => $f->reachedOffered,
            'months_left' => $f->monthsLeft, 'needed' => $f->needed?->minor(), 'date_passed' => $f->datePassed, 'still_to_save' => $f->datePassed ? $f->left?->minor() : null,
            'pace' => [$f->paceMonths, $f->paceFrom->minor(), $f->paceTo->minor(), $f->paceTo->minus($f->paceFrom)->minor(), $f->pace->minor(), $f->aboutMonths, $f->noProgress()],
            'series' => array_map(static fn (array $s): array => [$s['date'], $s['saved']->minor(), $s['today']], $f->series),
        ];
    }
}

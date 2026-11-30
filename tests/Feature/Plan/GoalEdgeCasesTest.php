<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Models\Category;
use App\Models\Goal;
use App\Money\Money;
use App\Plan\Gauge\Gauge;
use App\Plan\Gauge\GaugeFigures;
use App\Plan\Goals\Goals;
use App\Plan\Goals\GoalService;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.4, step 7: the edge cases of goals and the gauge (KEEP_0.4_PLAN.md,
 * "Done when"), each on a small household made in the test.
 */
class GoalEdgeCasesTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
    }

    public function test_a_goal_with_no_account_is_the_sum_of_its_entries_and_its_pace_counts_from_nothing(): void
    {
        $service = app(GoalService::class);
        $laptop = $service->add(['name' => 'New laptop', 'target' => Money::of('1800'), 'target_date' => '2027-03-31', 'money' => Goal::BY_HAND, 'starts_on' => '2026-08-01']);
        $service->addEntry($laptop, '2026-08-30', Money::of('300'), 'Cash in the drawer');
        $service->addEntry($laptop, '2026-10-01', Money::of('212.44'));

        $f = app(Goals::class)->figures($laptop, '2026-10-24');
        $this->assertNull($laptop->account_id);
        $this->assertSame('Recorded by hand', $laptop->moneyLabel());
        $this->assertSame(['512.44', '1287.56', 28], [$f->saved->toPlainString(), $f->left->toPlainString(), $f->percent]);
        // 5 months (November to March), $1,287.56 ÷ 5 = $257.512, rounded up.
        $this->assertSame([5, '257.52'], [$f->monthsLeft, $f->needed->toPlainString()]);
        // Younger than 3 months: the months before its start count as $0.00 saved.
        $this->assertSame(['0.00', '300.00', '100.00', 13], [$f->paceFrom->toPlainString(), $f->paceTo->toPlainString(), $f->pace->toPlainString(), $f->aboutMonths]);

        $this->expectException(KeepException::class);
        $service->add(['name' => 'Nothing', 'target' => null, 'money' => Goal::BY_HAND]);
    }

    public function test_a_goal_whose_date_has_passed_says_what_is_still_to_save_and_no_monthly_figure(): void
    {
        $goal = app(GoalService::class)->add(['name' => 'Next car', 'target' => Money::of('9000'), 'target_date' => '2026-09-30', 'money' => Goal::BY_HAND, 'starts_on' => '2026-01-15']);
        app(GoalService::class)->addEntry($goal, '2026-01-15', Money::of('7000'));

        $f = app(Goals::class)->figures($goal, '2026-10-24');
        $this->assertTrue($f->datePassed);
        $this->assertNull($f->monthsLeft);
        $this->assertNull($f->needed);
        $this->assertSame('2000.00', $f->left->toPlainString());
        // No progress in the last 3 months, and no date invented.
        $this->assertTrue($f->noProgress());
        $this->assertNull($f->aboutMonths);
    }

    public function test_the_amount_needed_is_rounded_up_and_a_target_this_month_counts_as_one(): void
    {
        $this->assertSame(8, Goals::monthsLeft('2026-10-24', '2027-06-30'));
        $this->assertSame(1, Goals::monthsLeft('2026-10-24', '2026-10-31'));
        $this->assertSame(1, Goals::monthsLeft('2026-10-24', '2026-11-14'));
        $this->assertNull(Goals::monthsLeft('2026-10-24', '2026-10-23'));

        $goal = app(GoalService::class)->add(['name' => 'Trip', 'target' => Money::of('2500'), 'target_date' => '2027-05-31', 'money' => Goal::BY_HAND]);
        $f = app(Goals::class)->figures($goal, '2026-10-24');
        $this->assertSame([7, '357.15'], [$f->monthsLeft, $f->needed->toPlainString()], '$2,500.00 over 7 months is $357.15, not $357.14');

        // 99.6% shows 99%, never 100%.
        $this->assertSame(99, Goals::percent(Money::of('99.60'), Money::of('100')));
        $this->assertSame(100, Goals::percent(Money::of('150'), Money::of('100')));
        $this->assertSame(0, Goals::percent(Money::of('-5'), Money::of('100')));
    }

    public function test_reached_is_offered_and_never_set_by_itself(): void
    {
        $goal = app(GoalService::class)->add(['name' => 'Bike', 'target' => Money::of('400'), 'money' => Goal::BY_HAND]);
        app(GoalService::class)->addEntry($goal, '2026-10-20', Money::of('400'));

        $f = app(Goals::class)->figures($goal->refresh(), '2026-10-24');
        $this->assertTrue($f->reachedOffered);
        $this->assertSame(100, $f->percent);
        $this->assertSame(Goal::ACTIVE, $goal->refresh()->status);

        app(GoalService::class)->setStatus($goal, Goal::REACHED);
        $this->assertSame(Goal::REACHED, $goal->refresh()->status);
    }

    public function test_an_over_earmarked_account_is_said_to_be_short_on_every_day_it_is_and_nothing_is_moved(): void
    {
        $savings = $this->account('Joint Savings', AccountKind::Savings, '500.00', '2026-01-01');
        $service = app(GoalService::class);
        $trip = $service->add(['name' => 'Trip', 'target' => Money::of('1000'), 'money' => Goal::EARMARK, 'account_id' => $savings->id, 'starts_on' => '2026-07-01']);
        $car = $service->add(['name' => 'Car', 'target' => Money::of('5000'), 'money' => Goal::EARMARK, 'account_id' => $savings->id, 'starts_on' => '2026-07-01']);
        $service->addEntry($trip, '2026-07-10', Money::of('300'));
        $service->addEntry($car, '2026-07-20', Money::of('400'));
        $this->typed($savings, '2026-08-05', '250.00', 'Deposit');

        $goals = app(Goals::class);
        $short = $goals->shortDays($savings, '2026-07-01', '2026-08-10');
        $this->assertSame('2026-07-20', array_key_first($short));
        $this->assertSame('2026-08-04', array_key_last($short));
        $this->assertSame('200.00', $short['2026-07-31']->toPlainString());
        $this->assertCount(16, $short);

        $e = $goals->earmarks($savings, '2026-07-31');
        $this->assertSame(['500.00', '700.00', '200.00', '-200.00'], [$e['balance']->toPlainString(), $e['earmarks']->toPlainString(), $e['short']->toPlainString(), $e['free']->toPlainString()]);
        // Keep doesn't move or cut any earmark.
        $this->assertSame('300.00', $goals->savedOn($trip, '2026-10-24')->toPlainString());
        // A goal's month-end table marks the month end that was short.
        $series = $goals->figures($car->refresh(), '2026-10-24')->series;
        $this->assertSame([['2026-07-31', '200.00'], ['2026-08-31', null], ['2026-09-30', null], ['2026-10-24', null]], array_map(static fn (array $s): array => [$s['date'], $s['short']?->toPlainString()], $series));
    }

    public function test_where_the_money_is_follows_the_rules(): void
    {
        $emergency = $this->account('Emergency Fund', AccountKind::Savings, '8000', '2026-01-01');
        $card = $this->account('Visa', AccountKind::Credit, '0', '2026-01-01');
        $service = app(GoalService::class);
        $fund = $service->add(['name' => 'Emergency fund', 'target' => null, 'target_months' => 4, 'money' => Goal::WHOLE, 'account_id' => $emergency->id, 'is_emergency' => true]);

        foreach ([
            'whole, twice' => ['name' => 'Other', 'target' => Money::of('10'), 'money' => Goal::WHOLE, 'account_id' => $emergency->id],
            'earmarks in a whole account' => ['name' => 'Other', 'target' => Money::of('10'), 'money' => Goal::EARMARK, 'account_id' => $emergency->id],
            'a card' => ['name' => 'Other', 'target' => Money::of('10'), 'money' => Goal::EARMARK, 'account_id' => $card->id],
            'a second emergency fund' => ['name' => 'Other', 'target' => null, 'target_months' => 3, 'money' => Goal::BY_HAND, 'is_emergency' => true],
        ] as $what => $values) {
            try {
                $service->add($values);
                $this->fail("{$what} was allowed");
            } catch (KeepException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(1, Goal::query()->count());
        $this->expectException(KeepException::class);
        $service->addEntry($fund, '2026-10-01', Money::of('10'));
    }

    public function test_zero_essential_spending_gives_no_number(): void
    {
        $checking = $this->account('Checking', AccountKind::Checking, '100', '2026-01-01');
        $emergency = $this->account('Emergency Fund', AccountKind::Savings, '3000', '2026-01-01');
        $this->typed($checking, '2026-01-05', '-20.00', 'Cinema', $this->starter('Fun › Entertainment'));
        app(GoalService::class)->add(['name' => 'Emergency fund', 'target' => null, 'target_months' => 3, 'money' => Goal::WHOLE, 'account_id' => $emergency->id, 'is_emergency' => true]);
        $gauge = app(Gauge::class);

        // First use: nothing is marked until the set is saved.
        $this->assertSame(GaugeFigures::FIRST_USE, $gauge->figures('2026-10-24')->state);
        $this->assertCount(13, $gauge->suggestedIds());
        $this->assertSame(0, Category::query()->where('essential', true)->count());

        $gauge->saveEssentials($gauge->suggestedIds());
        $g = $gauge->figures('2026-10-24');
        $this->assertSame(GaugeFigures::NO_ESSENTIAL, $g->state);
        $this->assertSame('0.00', $g->monthly->toPlainString());
        $this->assertNull($g->tenths);
        $this->assertNull($g->months());
    }

    public function test_under_3_months_of_history_there_is_no_gauge_unless_a_figure_is_typed(): void
    {
        $checking = $this->account('Checking', AccountKind::Checking, '100', '2026-08-01');
        $emergency = $this->account('Emergency Fund', AccountKind::Savings, '0', '2026-08-01');
        $groceries = $this->starter('Food › Groceries');
        $this->typed($checking, '2026-08-02', '-400.00', 'Safeway', $groceries);
        $this->typed($checking, '2026-09-02', '-500.00', 'Safeway', $groceries);
        app(GoalService::class)->add(['name' => 'Emergency fund', 'target' => null, 'money' => Goal::WHOLE, 'account_id' => $emergency->id, 'is_emergency' => true]);
        $gauge = app(Gauge::class);
        $gauge->saveEssentials([$groceries->id]);

        $g = $gauge->figures('2026-10-24');
        $this->assertSame(GaugeFigures::SHORT_HISTORY, $g->state);
        $this->assertSame(2, $g->monthsAvailable);
        $this->assertNull($g->monthly);

        // A typed figure; emergency money of zero is 0.0 months.
        $gauge->saveSettings(Gauge::TYPED_SOURCE, Money::of('3000'), null);
        $typed = $gauge->figures('2026-10-24');
        $this->assertSame([GaugeFigures::READY, 'typed', '0.0'], [$typed->state, $typed->source, $typed->months()]);
        $this->assertSame('2026-10-24', $typed->typedOn);

        // From 3 months on, the history is there (the average of the months there are).
        $this->typed($checking, '2026-10-02', '-600.00', 'Safeway', $groceries);
        $history = $gauge->figures('2026-11-05');
        $this->assertSame([3, '500.00'], [$history->historyMonths, $history->historyMonthly->toPlainString()]);
    }
}

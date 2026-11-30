<?php

namespace Tests\Feature\Plan;

use App\Models\Account;
use App\Models\Goal;
use App\Models\PlannedItem;
use App\Money\Money;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Goals\GoalService;
use App\Sample\SampleHousehold;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Keep 0.4: removing the sample household removes the goals whose money is in
 * its accounts and the one-time items in them (they hold its accounts), and
 * keeps a goal recorded by hand, which is the person's own.
 */
class SampleRemovalTest extends TestCase
{
    use LoadsTheSample;
    use RunsOnEngines;

    public function test_the_sample_goes_with_its_goals_and_one_time_items(): void
    {
        $this->loadTheSample();
        $savings = Account::query()->where('name', 'Joint Savings')->sole();
        $checking = Account::query()->where('name', 'Everyday Checking')->sole();
        $trip = app(GoalService::class)->add(['name' => 'Trip', 'target' => Money::of('1500'), 'money' => Goal::EARMARK, 'account_id' => $savings->id]);
        app(GoalService::class)->addEntry($trip, '2026-10-01', Money::of('400'));
        app(GoalService::class)->add(['name' => 'Laptop', 'target' => Money::of('900'), 'money' => Goal::BY_HAND]);
        app(PlannedItems::class)->add(['date' => '2026-11-18', 'account_id' => $checking->id, 'amount' => Money::of('-212'), 'name' => 'Car registration']);

        app(SampleHousehold::class)->remove();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(['Laptop'], Goal::query()->pluck('name')->all());
        $this->assertSame(0, PlannedItem::query()->count());
    }
}

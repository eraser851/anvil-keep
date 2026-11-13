<?php

namespace Tests\Feature\Fixes;

use App\Models\RecurringItem;
use App\Money\Money;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use Carbon\CarbonImmutable;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.6: a recurring item keeps its day of the month. A short
 * month uses its last day, and the next month goes back to the item's day:
 * a bill on the 31st is on February 28 and then March 31, not March 28 for
 * good.
 */
class MonthEndAnchorTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_bill_on_the_31st_comes_back_to_the_31st_after_february(): void
    {
        $account = $this->account('Main checking', on: '2025-10-31');
        $rent = $this->item($account->id, '2026-01-31');

        $this->typed($account, '2026-01-31', '-1400.00', 'Rent');
        app(RecurringService::class)->refresh($rent, '2026-02-05');
        $this->assertSame('2026-02-28', $rent->refresh()->next_date->format('Y-m-d'));

        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31'], $this->dates($rent, '2026-02-01', '2026-05-31'));

        $this->typed($account, '2026-02-28', '-1400.00', 'Rent');
        app(RecurringService::class)->refresh($rent, '2026-03-05');
        $this->assertSame('2026-03-31', $rent->refresh()->next_date->format('Y-m-d'));
        $this->assertSame(['2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31'], $this->dates($rent, '2026-03-01', '2026-07-31'));
    }

    public function test_the_30th_and_every_three_months_keep_their_day_too(): void
    {
        $account = $this->account('Main checking', on: '2025-10-31');
        $water = $this->item($account->id, '2026-02-28', Rhythm::Monthly, 30, 'Water');
        $this->assertSame(['2026-02-28', '2026-03-30', '2026-04-30'], $this->dates($water, '2026-02-01', '2026-04-30'));

        $insurance = $this->item($account->id, '2025-11-30', Rhythm::Quarterly, null, 'Insurance');
        $this->typed($account, '2025-11-30', '-1400.00', 'Insurance');
        app(RecurringService::class)->refresh($insurance, '2025-12-05');
        $this->assertSame('2026-02-28', $insurance->refresh()->next_date->format('Y-m-d'));
        $this->assertSame(['2026-02-28', '2026-05-30', '2026-08-30'], $this->dates($insurance, '2026-01-01', '2026-09-30'));
    }

    public function test_changing_the_next_date_sets_the_day_again(): void
    {
        $account = $this->account('Main checking', on: '2025-10-31');
        $rent = $this->item($account->id, '2026-01-31');

        app(RecurringService::class)->update($rent, ['next_date' => '2026-02-15']);

        $this->assertSame(['2026-02-15', '2026-03-15'], $this->dates($rent->refresh(), '2026-02-01', '2026-03-31'));
    }

    private function item(int $accountId, string $next, Rhythm $rhythm = Rhythm::Monthly, ?int $day = null, string $name = 'Rent'): RecurringItem
    {
        $item = app(RecurringService::class)->add(['name' => $name, 'kind' => RecurringItem::BILL, 'account_id' => $accountId, 'rhythm' => $rhythm, 'amount' => Money::of('1400'), 'next_date' => $next] + ($day === null ? [] : ['anchor_day' => $day]));

        return $item->refresh();
    }

    /** @return list<string> */
    private function dates(RecurringItem $item, string $from, string $to): array
    {
        return array_map(fn (CarbonImmutable $d): string => $d->format('Y-m-d'), app(RecurringService::class)->schedule($item, $from, $to));
    }
}

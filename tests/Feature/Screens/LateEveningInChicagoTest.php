<?php

namespace Tests\Feature\Screens;

use Anvil\Core\Clock;
use Anvil\Platform\SettingsStore;
use App\Accounts\AccountKind;
use App\Models\RecurringItem;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\Show;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * "Today" and "this month" follow the install's time zone (Settings > General),
 * through the shared Anvil\Core\Clock. Stored dates do not change.
 *
 * The hour that matters is a US evening: 11 p.m. in Chicago on November 13 is
 * already 5 a.m. on November 14 in UTC, and 11 p.m. on November 30 is already
 * December in UTC. Before the clock, Keep's pages asked the system clock (UTC),
 * so a new transaction was dated tomorrow, the bill due today was "not seen
 * yet", and on the last evening of a month the budget opened next month.
 */
class LateEveningInChicagoTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingsStore::class)->write(['business' => ['name' => 'Moreno household', 'address' => null], 'timezone' => 'America/Chicago', 'currency' => 'USD']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** 23:00 on November 13, 2026, Central Standard Time (UTC-6). */
    private function elevenAtNight(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-14 05:00:00', 'UTC'));
    }

    /** 23:00 on November 30, 2026 in Chicago: December 1 in UTC. */
    private function lastEveningOfNovember(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'UTC'));
    }

    public function test_the_clock_is_on_the_households_time_zone(): void
    {
        $this->elevenAtNight();

        $this->assertSame('America/Chicago', Clock::zone());
        $this->assertSame('2026-11-13', DateOnly::today()->format('Y-m-d'));
        $this->assertSame('2026-11', Month::current());

        $this->lastEveningOfNovember();
        $this->assertSame('2026-11', Month::current());
    }

    public function test_a_new_transaction_defaults_to_todays_date_there(): void
    {
        $this->account('Everyday Checking', AccountKind::Checking, '100', '2026-10-31');
        $this->account('Rainy Day Savings', AccountKind::Savings, '500', '2026-10-31');
        $this->elevenAtNight();

        foreach (['transactions.create', 'transfers.create'] as $name) {
            $xpath = $this->xpath($this->htmlDocument($this->get(route($name))->assertOk()->getContent()));
            $this->assertSame('2026-11-13', $xpath->query('//input[@name="date"]')->item(0)?->getAttribute('value'), $name);
        }
    }

    public function test_a_bill_due_today_is_due_today_not_late(): void
    {
        $account = $this->account('Everyday Checking', AccountKind::Checking, '1000', '2026-10-31');
        app(RecurringService::class)->add(['name' => 'Rent', 'kind' => RecurringItem::BILL, 'account_id' => $account->id, 'rhythm' => 'monthly', 'amount' => Money::of('-1400'), 'next_date' => '2026-11-13']);
        $this->elevenAtNight();

        $xpath = $this->xpath($this->htmlDocument($this->get(route('bills.index'))->assertOk()->getContent()));
        $todayCell = $xpath->query('//td[@aria-current="date"]');

        $this->assertSame(1, $todayCell->length);
        $this->assertSame('13', trim($xpath->query('.//span[@class="day"]', $todayCell->item(0))->item(0)->textContent));
        $this->assertStringContainsString('Rent', $todayCell->item(0)->textContent);
        $this->assertStringContainsString('Due', $todayCell->item(0)->textContent);
        $this->assertStringNotContainsString('Not seen yet', $todayCell->item(0)->textContent);
    }

    public function test_on_the_last_evening_of_the_month_the_budget_is_still_that_month(): void
    {
        $this->account('Everyday Checking', AccountKind::Checking, '1000', '2026-10-31');
        $this->lastEveningOfNovember();

        $this->get(route('budget'))->assertOk()
            ->assertSee('<strong>November 2026</strong>', false)
            ->assertDontSee('<strong>December 2026</strong>', false);
    }

    public function test_home_says_today_is_the_13th(): void
    {
        $this->account('Everyday Checking', AccountKind::Checking, '1000', '2026-10-31');
        $this->elevenAtNight();

        $this->get(route('home'))->assertOk()
            ->assertSee('Today, Nov 13')
            ->assertSee('Balances as of today, November 13, 2026.');
    }

    public function test_home_says_an_unfinished_reconciliation_was_started_that_evening(): void
    {
        $account = $this->account('Everyday Checking', AccountKind::Checking, '1000', '2026-10-31');
        $this->elevenAtNight();
        app(ReconciliationService::class)->start($account, '2026-11-10', Money::of('1000'));

        $this->get(route('home'))->assertOk()
            ->assertSee('Started Nov 13, 2026')
            ->assertDontSee('Started Nov 14, 2026');
    }

    public function test_a_reports_part_month_marker_is_the_local_month_and_day(): void
    {
        $account = $this->account('Everyday Checking', AccountKind::Checking, '1000', '2026-05-31');
        $this->typed($account, '2026-11-02', '-25.00', 'Corner Market');
        $this->lastEveningOfNovember();

        $this->get(route('reports.in-out', ['from' => '2026-06', 'to' => '2026-11']))->assertOk()
            ->assertSee('* November to the 30th.');

        $this->elevenAtNight();
        $this->get(route('reports.in-out', ['from' => '2026-06', 'to' => '2026-11']))->assertOk()
            ->assertSee('* November to the 13th.');
    }

    public function test_a_moment_is_shown_on_the_households_clock(): void
    {
        $this->elevenAtNight();

        // 04:10 UTC on November 14 is 10:10 p.m. on November 13 in Chicago: today, not tomorrow.
        $moment = CarbonImmutable::parse('2026-11-14 04:10:00', 'UTC');

        $this->assertSame('Today, 10:10 PM', Show::relativeMoment($moment));
        $this->assertSame('Nov 13, 2026, 10:10 PM', Show::moment($moment));
    }
}

<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Models\Account;
use App\Models\RecurringItem;
use App\Money\Money;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\Event;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\CashFlow\Projection;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.4, step 8: the edge cases of recurring additions and cash flow
 * (KEEP_0.4_PLAN.md, "Done when" and section C), each on a small household
 * made in the test, "today" October 24, 2026.
 */
class CashFlowEdgeCasesTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private Account $checking;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->checking = $this->account('Checking', AccountKind::Checking, '1000.00', '2026-01-01');
    }

    public function test_an_overdue_item_is_assumed_tomorrow_and_then_skipped(): void
    {
        $gym = $this->item('Gym', '-68.00', '2026-10-20');

        $p = app(CashFlow::class)->project('2026-10-24', 30, false);
        $day1 = $p->accounts[0]->days[0];
        $this->assertSame('2026-10-25', $day1['date']);
        $this->assertSame([['Gym', '-68.00', Event::OVERDUE, '2026-10-20']], array_map(static fn (Event $e): array => [$e->name, $e->amount->toPlainString(), $e->kind, $e->since], $day1['events']));
        $this->assertSame('Overdue since Oct 20, assumed tomorrow', $day1['events'][0]->note());
        // November 20 is still expected.
        $this->assertSame('-68.00', $this->eventsOn($p, '2026-11-20'));

        app(RecurringService::class)->skip($gym, '2026-10-20');
        $this->assertSame('2026-11-20', $gym->refresh()->next_date->format('Y-m-d'), 'a skipped date that has passed no longer holds the next date back');
        $this->assertSame([], app(RecurringService::class)->notSeenYet('2026-10-24'));

        $after = app(CashFlow::class)->project('2026-10-24', 30, false);
        $this->assertSame([], $after->accounts[0]->days[0]['events'], 'skipped: it leaves the projection');
        $this->assertSame('-68.00', $this->eventsOn($after, '2026-11-20'));
        $this->assertSame('932.00', $after->accounts[0]->end()->toPlainString());

        // Undone: expected again, overdue again.
        app(RecurringService::class)->unskip($gym->refresh(), '2026-10-20');
        $this->assertSame('2026-10-20', $gym->refresh()->next_date->format('Y-m-d'));
        $this->assertSame(Event::OVERDUE, app(CashFlow::class)->project('2026-10-24', 30, false)->accounts[0]->days[0]['events'][0]->kind);
    }

    public function test_it_was_paid_marks_the_overdue_date_and_older_ones_are_listed_not_counted(): void
    {
        $gym = $this->item('Gym', '-68.00', '2026-10-20');
        $paid = $this->typed($this->checking, '2026-10-12', '-64.00', 'PAYPAL *YMCA');
        app(RecurringService::class)->markPaid($gym, '2026-10-20', $paid);
        $this->assertSame('2026-11-20', $gym->refresh()->next_date->format('Y-m-d'));
        $this->assertSame([], app(CashFlow::class)->project('2026-10-24', 30, false)->accounts[0]->overdue());

        // Overdue by more than 45 days: listed, not counted.
        $old = $this->item('Old dues', '-25.00', '2026-08-15', Rhythm::Yearly);
        $p = app(CashFlow::class)->project('2026-10-24', 30, false);
        $this->assertSame([['Old dues', '2026-08-15']], array_map(static fn (array $l): array => [$l['item']->name, $l['since']], $p->accounts[0]->overdueListed));
        $this->assertSame([], $p->accounts[0]->overdue());
        $this->assertNotNull($old);
    }

    public function test_an_item_past_its_end_date_has_no_occurrences(): void
    {
        $piano = $this->item('Piano lessons', '-120.00', '2026-11-19');
        app(RecurringService::class)->update($piano, ['ends_on' => '2026-12-31']);

        $p = app(CashFlow::class)->project('2026-10-24', 90, false);
        $this->assertSame('-120.00', $this->eventsOn($p, '2026-11-19'));
        $this->assertSame('-120.00', $this->eventsOn($p, '2026-12-19'));
        $this->assertNull($this->eventsOn($p, '2027-01-19'));
        $this->assertSame(['2026-11-19', '2026-12-19'], array_map(static fn ($d): string => $d->format('Y-m-d'), app(RecurringService::class)->schedule($piano->refresh(), '2026-11-01', '2027-03-31')));

        // Past its end, with its last two paid, nothing is "not seen yet" and nothing is expected.
        $this->typed($this->checking, '2026-11-19', '-120.00', 'Piano lessons');
        $this->typed($this->checking, '2026-12-19', '-120.00', 'Piano lessons');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-10 12:00', 'UTC'));
        app(RecurringService::class)->refresh($piano->refresh(), '2027-02-10');
        $this->assertSame([], app(RecurringService::class)->notSeenYet('2027-02-10'));
        $this->assertSame([], app(CashFlow::class)->project('2027-02-10', 90, false)->accounts[0]->overdue());
        $this->assertSame([], app(RecurringService::class)->coming('2027-02-10')['items']);

        $this->expectException(KeepException::class);
        app(RecurringService::class)->update($piano->refresh(), ['ends_on' => '2026-11-01']);
    }

    public function test_a_future_occurrence_can_be_skipped_and_the_skip_undone(): void
    {
        $spotify = $this->item('Spotify', '-11.99', '2026-11-08');
        app(RecurringService::class)->skip($spotify, '2026-11-08');

        $this->assertSame('2026-11-08', $spotify->refresh()->next_date->format('Y-m-d'), 'the next date stays: "Nov 8 skipped, then Dec 8"');
        $this->assertSame('2026-12-08', app(RecurringService::class)->nextExpected($spotify)->format('Y-m-d'));
        $p = app(CashFlow::class)->project('2026-10-24', 60, false);
        $this->assertNull($this->eventsOn($p, '2026-11-08'));
        $this->assertSame('-11.99', $this->eventsOn($p, '2026-12-08'));
        $this->assertSame('skipped', collect(app(RecurringService::class)->calendar('2026-11-01', '2026-11-30', '2026-10-24'))->firstWhere('item.id', $spotify->id)['status']);

        app(RecurringService::class)->unskip($spotify, '2026-11-08');
        $this->assertSame('-11.99', $this->eventsOn(app(CashFlow::class)->project('2026-10-24', 30, false), '2026-11-08'));

        // A date that isn't one of the item's can't be skipped.
        $this->expectException(KeepException::class);
        app(RecurringService::class)->skip($spotify, '2026-11-09');
    }

    public function test_a_one_time_item_counts_until_it_is_done(): void
    {
        $planned = app(PlannedItems::class)->add(['date' => '2026-11-18', 'account_id' => $this->checking->id, 'amount' => Money::of('-212.00'), 'name' => 'Car registration']);
        $p = app(CashFlow::class)->project('2026-10-24', 30, false);
        $this->assertSame('-212.00', $this->eventsOn($p, '2026-11-18'));
        $this->assertSame('One-time', $p->accounts[0]->days[24]['events'][0]->note());

        $paid = $this->typed($this->checking, '2026-10-23', '-212.00', 'DMV');
        app(PlannedItems::class)->link($planned, $paid);
        $this->assertNull($this->eventsOn(app(CashFlow::class)->project('2026-10-24', 30, false), '2026-11-18'));
        // Its payment is not everyday spending.
        $this->assertSame('0.00', app(CashFlow::class)->everyday($this->checking->refresh(), '2026-10-24')->total->toPlainString());
    }

    public function test_a_transfer_between_two_included_accounts_nets_to_zero_and_one_out_is_money_out(): void
    {
        $wallet = $this->account('Wallet', AccountKind::Cash, '50.00', '2026-01-01');
        $savings = $this->account('Savings', AccountKind::Savings, '0', '2026-01-01');
        $this->item('Cash top-up', '-40.00', '2026-11-02', Rhythm::Monthly, $wallet->id);
        $this->item('To savings', '-100.00', '2026-11-04', Rhythm::Monthly, $savings->id);

        $p = app(CashFlow::class)->project('2026-10-24', 30, false);
        $this->assertSame(['1000.00', '50.00'], [$p->accounts[0]->start->toPlainString(), $p->accounts[1]->start->toPlainString()]);
        $this->assertSame(['860.00', '90.00'], [$p->accounts[0]->end()->toPlainString(), $p->accounts[1]->end()->toPlainString()]);
        $this->assertSame('950.00', $p->all[29]['end']->toPlainString(), 'added up, the top-up nets to zero and the savings transfer leaves');
    }

    public function test_everyday_spending_uses_the_days_a_newer_account_has(): void
    {
        $card = app(AccountService::class)->add('New checking', AccountKind::Checking, Money::of('500'), '2026-10-05');
        $this->typed($card, '2026-10-06', '-38.00', 'Corner shop');
        $this->typed($card, '2026-10-10', '25.00', 'Refund');

        $e = app(CashFlow::class)->everyday($card, '2026-10-24');
        $this->assertSame(['2026-10-05', '2026-10-23', 19, '-38.00', 1, '25.00'], [$e->start, $e->end, $e->days, $e->total->toPlainString(), $e->count, $e->refundsNotCounted->toPlainString()]);
        $this->assertTrue($e->isShort());
        // Spread evenly, half up, adding up exactly: −$2.00 a day.
        $this->assertSame(['-2.00', '-38.00'], [$e->through(1)->toPlainString(), $e->through(19)->toPlainString()]);
    }

    public function test_cash_is_left_out_of_the_warning_unless_switched_on_and_the_cause_is_the_largest_money_out(): void
    {
        $wallet = $this->account('Wallet', AccountKind::Cash, '30.00', '2026-01-01');
        $cashFlow = app(CashFlow::class);
        $cashFlow->saveAccount($wallet, null, Money::of('25'), null);
        $this->item('Lunch club', '-10.00', '2026-11-02', Rhythm::Monthly, null, $wallet->id);

        $this->assertNull($cashFlow->project('2026-10-24', 30, false)->account($wallet->id)->warning);

        $cashFlow->saveAccount($wallet->refresh(), null, Money::of('25'), true);
        $warning = $cashFlow->project('2026-10-24', 30, false)->account($wallet->id)->warning;
        $this->assertSame(['2026-11-02', '20.00', '25.00', 'Lunch club', '5.00'], [$warning['date'], $warning['balance']->toPlainString(), $warning['cushion']->toPlainString(), $warning['cause'], $warning['below']->toPlainString()]);

        // Checking has the warning by its kind; a cushion below zero is refused.
        $this->assertTrue(CashFlow::warns($this->checking));
        $this->expectException(KeepException::class);
        $cashFlow->saveAccount($this->checking, null, Money::of('-1'), null);
    }

    public function test_an_archived_account_is_never_included_and_savings_only_when_switched_on(): void
    {
        $savings = $this->account('Savings', AccountKind::Savings, '10', '2026-01-01');
        $old = $this->account('Old checking', AccountKind::Checking, '0', '2026-01-01');
        app(AccountService::class)->archive($old);
        $cashFlow = app(CashFlow::class);
        $this->assertSame([$this->checking->id], $cashFlow->accounts()->modelKeys());

        $cashFlow->saveAccount($savings, true, Money::zero(), null);
        $this->assertSame([$this->checking->id, $savings->id], $cashFlow->accounts()->modelKeys());
        $cashFlow->saveAccount($this->checking->refresh(), false, Money::zero(), null);
        $this->assertSame([$savings->id], $cashFlow->accounts()->modelKeys());
    }

    private function item(string $name, string $amount, string $next, Rhythm $rhythm = Rhythm::Monthly, ?int $transferTo = null, ?int $accountId = null): RecurringItem
    {
        return app(RecurringService::class)->add([
            'name' => $name, 'kind' => RecurringItem::BILL, 'payee' => $name, 'account_id' => $accountId ?? $this->checking->id,
            'transfer_account_id' => $transferTo, 'rhythm' => $rhythm, 'amount' => Money::of($amount), 'next_date' => $next,
        ]);
    }

    /** The first account's events on a day, added up ("-68.00"), or null for none. */
    private function eventsOn(Projection $p, string $date): ?string
    {
        foreach ($p->accounts[0]->days as $day) {
            if ($day['date'] === $date) {
                return $day['events'] === [] ? null : Money::sum(array_map(static fn (Event $e): Money => $e->amount, $day['events']))->toPlainString();
            }
        }

        return null;
    }
}

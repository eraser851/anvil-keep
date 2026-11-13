<?php

namespace Tests\Feature\Fixes;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Budget\BudgetService;
use App\History\Action;
use App\History\History;
use App\Money\Money;
use App\Support\KeepException;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.3 (plan decision W3): an archived account stays in every
 * past total. Archiving only hides it from pickers and lists, and asks for a
 * zero balance or the day it closed first. Today's balances and net worth
 * are as they were.
 */
class ArchivedAccountTotalsTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_past_month_is_the_same_after_an_account_is_archived(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $main = $this->account('Main checking');
        $old = $this->account('Old checking');
        $this->typed($main, '2026-03-04', '-40.00', 'Corner Market', $groceries);
        $this->typed($old, '2026-03-05', '-60.00', 'Corner Market', $groceries);
        $this->typed($old, '2026-03-06', '-15.00', 'Bus pass');
        $this->typed($old, '2026-03-20', '75.00', 'Closing transfer in');
        app(BudgetService::class)->setAmounts('2026-03', [$groceries->id => Money::of('120')]);

        $spendingBefore = app(Balances::class)->spendingMonth(2026, 3);
        $budgetBefore = app(BudgetService::class)->month('2026-03')->line('Food › Groceries');

        app(AccountService::class)->archive($old);

        $spendingAfter = app(Balances::class)->spendingMonth(2026, 3);
        $budgetAfter = app(BudgetService::class)->month('2026-03')->line('Food › Groceries');

        $this->assertSame('$115.00', $spendingAfter->totalOut->format());
        $this->assertSame($spendingBefore->totalOut->format(), $spendingAfter->totalOut->format());
        $this->assertSame($spendingBefore->totalIn->format(), $spendingAfter->totalIn->format());
        $this->assertSame(['$100.00', '$20.00'], [$budgetAfter->spent->format(), $budgetAfter->left->format()]);
        $this->assertSame($budgetBefore->spent->format(), $budgetAfter->spent->format());

        // The month's list of transactions still adds up to its totals.
        $this->get(route('spending', ['month' => '2026-03']))->assertOk()->assertSee('Bus pass');
    }

    public function test_archiving_an_account_with_a_balance_asks_for_the_day_it_closed(): void
    {
        $card = $this->account('Fuel card', AccountKind::Credit, '-120.00', '2026-01-31');

        try {
            app(AccountService::class)->archive($card);
            $this->fail('An account with a balance was archived with no closing day.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('the day it closed', $e->getMessage());
        }

        $this->assertFalse($card->refresh()->isArchived());

        app(AccountService::class)->archive($card, '2026-06-30');

        $this->assertTrue($card->refresh()->isArchived());
        $this->assertSame('2026-06-30', $card->closed_on->format('Y-m-d'));
        $this->assertSame('2026-06-30', History::of('account', $card->id)->firstWhere('action', Action::ACCOUNT_ARCHIVED)->new_values['closed_on']);

        // Up to the day it closed it counts in what you owe; from that day it doesn't.
        $this->assertSame('$120.00', app(Balances::class)->home('2026-06-29')->owe->format());
        $this->assertSame('$0.00', app(Balances::class)->home('2026-06-30')->owe->format());
        $this->assertSame('$0.00', app(Balances::class)->home(now())->owe->format());
    }

    public function test_the_closing_day_is_checked(): void
    {
        $card = $this->account('Fuel card', AccountKind::Credit, '-120.00', '2026-01-31');
        $this->typed($card, '2026-05-10', '-5.00', 'Fuel');

        foreach (['2026-05-09' => 'on or after', now()->addDay()->format('Y-m-d') => 'today or earlier'] as $day => $words) {
            try {
                app(AccountService::class)->archive($card, $day);
                $this->fail("A closing day of {$day} was taken.");
            } catch (KeepException $e) {
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }
    }

    public function test_the_archive_form_asks_for_the_closing_day_without_javascript(): void
    {
        $card = $this->account('Fuel card', AccountKind::Credit, '-120.00', '2026-01-31');
        $this->typed($card, '2026-05-10', '-5.00', 'Fuel');

        $this->get(route('accounts.edit', $card))->assertOk()->assertSee('name="closed_on"', false);
        $this->post(route('accounts.archive', $card))->assertSessionHasErrors('closed_on');
        $this->post(route('accounts.archive', $card), ['closed_on' => '2026-06-30'])->assertRedirect(route('accounts.index'));
        $this->assertTrue($card->refresh()->isArchived());
    }

    public function test_an_account_with_no_balance_is_archived_as_before_and_leaves_the_pickers(): void
    {
        $old = $this->account('Old checking');
        $this->typed($old, '2026-03-05', '-60.00', 'Corner Market');
        $this->typed($old, '2026-03-20', '60.00', 'Refund');

        app(AccountService::class)->archive($old);

        $this->assertTrue($old->refresh()->isArchived());
        $this->get(route('transactions.create'))->assertOk()->assertDontSee('Old checking');
        $this->get(route('accounts.index'))->assertOk()->assertSeeInOrder(['Archived accounts', 'Old checking']);
    }
}

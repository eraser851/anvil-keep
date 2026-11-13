<?php

namespace Tests\Feature\Screens;

use App\Accounts\AccountKind;
use App\Models\Account;
use App\Models\AccountOfxId;
use App\Models\Transaction;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * Accounts (plan item 4; mockup screens 3 to 6): the list by kind, one
 * account's page with its balance on any day (KM21) and its transactions
 * with the balance after each, and adding, editing, archiving (KM20),
 * restoring and deleting.
 */
class AccountsScreenTest extends TestCase
{
    use BuildsTheHousehold;
    use RunsOnEngines;

    public function test_the_accounts_page_lists_them_by_kind_with_subtotals(): void
    {
        $this->buildTheHousehold();

        $this->get(route('accounts.index'))->assertOk()->assertSeeInOrder([
            'Your accounts by kind', 'Balances as of today, October 24, 2026.',
            'Checking', '$4,218.36', 'Everyday Checking', 'Today, 9:41 AM', '$4,218.36',
            'Savings', '$20,655.12', 'Joint Savings', 'Typed in, no imports', '$12,650.00', 'Emergency Fund', 'Today, 9:30 AM', '$8,005.12',
            'Credit cards', "\u{2212}\$1,602.97", 'Travel Rewards Visa', "\u{2212}\$1,284.57", 'Everyday Cash Mastercard', 'Yesterday, 7:05 PM', "\u{2212}\$318.40",
            'Cash', '$142.00', 'Wallet cash',
            'Loans', "\u{2212}\$14,872.19", 'Car loan',
            'Other', '$3,412.88', 'Health savings (HSA)',
            'Archived accounts (2)', 'College checking', 'Checking · Old Mill Bank · ending 0375', 'Restore', 'Fuel Rewards card', 'Restore',
        ]);
    }

    public function test_an_accounts_page_shows_its_balance_today_this_month_and_on_a_date(): void
    {
        $this->buildTheHousehold();
        $chk = $this->accounts['chk'];

        $this->get(route('accounts.show', $chk))->assertOk()->assertSeeInOrder([
            'Checking · Northfield Credit Union · ending 4417 · opening balance $3,046.32 on September 30, 2026',
            'Balance today', '$4,218.36', 'October 24, 2026',
            'Money in, October', '+$6,432.43', 'Transfers included',
            'Money out, October', "\u{2212}\$5,260.39",
            'Last import', 'Today', '9:41 AM, 42 added',
        ])->assertSee('northfield-checking-oct-2026.csv</a>, today at 9:41 AM: 42 added, 3 possible duplicates skipped, 2 rows not read', false)
            ->assertSee('Saved today: date from Transaction Date (MM/DD/YYYY), payee from Description, money out from Debit, money in from Credit, memo from Memo');

        // "$3,046.32 at the end of September 30, 2026" (KM21), and no balance before the opening date.
        $this->get(route('accounts.show', [$chk, 'on' => '2026-09-30']))->assertOk()
            ->assertSee('<strong class="amount">$3,046.32</strong> at the end of September 30, 2026: the opening balance plus every transaction up to and including that day.', false);
        $this->get(route('accounts.show', [$chk, 'on' => '2026-10-14']))->assertSee('$2,516.76</strong> at the end of October 14, 2026', false);
        $this->get(route('accounts.show', [$chk, 'on' => '2026-09-29']))->assertSee('There is no balance for September 29, 2026: it is before the opening date, September 30, 2026.');
    }

    public function test_an_accounts_transactions_show_the_balance_after_each_25_a_page(): void
    {
        $this->buildTheHousehold();
        $chk = $this->accounts['chk'];

        $response = $this->get(route('accounts.show', $chk))->assertOk();
        $response->assertSeeInOrder([
            'AMC Bay Street 16', 'Fun › Entertainment', "\u{2212}\$32.25", 'Balance after: ', '$4,218.36',
            'Whole Foods Market', "\u{2212}\$49.32", '$4,250.61',
            'Target', 'Returned the lamp', '+$18.99', '$4,299.93',
            'Paypal', 'Needs a category', "\u{2212}\$64.00", '$4,280.94',
        ], false)->assertSee('Showing the latest 25 of 46 in October 2026.')->assertSee('Next 21');

        // Transfers show as their own side, with "To" the other account (KM1).
        $response->assertSeeInOrder(['ATM Withdrawal Northfield CU Broadway', 'To Wallet cash', 'Transfer', "\u{2212}\$100.00", '$4,383.93']);

        $this->get(route('accounts.show', [$chk, 'page' => 2]))->assertOk()->assertSee('Showing 26 to 46 of 46 in October 2026.')->assertSee('Previous page');

        // Only the uncategorized ones (3 in Everyday Checking), and a search by amount.
        $this->get(route('accounts.show', [$chk, 'uncategorized' => 1]))->assertSee('Only uncategorized (3)')->assertSee('Showing all 3 in October 2026.');
        $this->get(route('accounts.show', [$chk, 'q' => '213.58']))->assertSee('Showing all 1 in October 2026.')->assertSee('Costco');
    }

    public function test_adding_an_account_with_what_was_owed(): void
    {
        $this->at('2026-10-24 12:00');

        $this->get(route('accounts.create'))->assertOk()
            ->assertSee('value="2026-09-30"', false)
            ->assertSee('I owed this much')
            ->assertSee('Only the last four. Keep never asks for a full account number');

        $this->post(route('accounts.store'), [
            'name' => 'Travel Rewards Visa', 'kind' => 'credit', 'opened_on' => '2026-09-30', 'opening' => '574.91',
            'opening_sign' => 'owe', 'institution' => 'Lakeshore Bank', 'last4' => '7741',
        ])->assertRedirect();

        $visa = Account::query()->sole();
        $this->assertSame(-57491, $visa->opening_balance_minor);
        $this->assertSame(AccountKind::Credit, $visa->kind);
        $this->get(route('accounts.show', $visa))->assertSee('Added Travel Rewards Visa.')->assertSee("\u{2212}\$574.91");
    }

    public function test_the_account_form_refuses_a_full_number_a_taken_name_and_an_unreadable_amount(): void
    {
        $this->post(route('accounts.store'), ['name' => 'Checking', 'kind' => 'checking', 'opened_on' => '2026-09-30', 'opening' => '10', 'opening_sign' => 'have', 'last4' => '123456789'])
            ->assertSessionHasErrors(['last4' => 'Enter only the last four digits. Keep never asks for a full account number.']);

        $this->post(route('accounts.store'), ['name' => 'Checking', 'kind' => 'checking', 'opened_on' => '2026-09-30', 'opening' => '12.345', 'opening_sign' => 'have'])
            ->assertSessionHasErrors('form');
        $this->assertSame(0, Account::query()->count());

        $this->post(route('accounts.store'), ['name' => 'Checking', 'kind' => 'checking', 'opened_on' => '2026-09-30', 'opening' => '10', 'opening_sign' => 'have']);
        $this->post(route('accounts.store'), ['name' => 'checking', 'kind' => 'savings', 'opened_on' => '2026-09-30', 'opening' => '', 'opening_sign' => 'have'])
            ->assertSessionHasErrors(['form' => 'You already have an account called checking.']);
    }

    public function test_editing_an_account(): void
    {
        $this->buildTheHousehold();
        $visa = $this->accounts['visa'];

        $this->get(route('accounts.edit', $visa))->assertOk()
            ->assertSee('Edit Travel Rewards Visa')
            ->assertSee('value="574.91"', false)
            ->assertSee('Matched by the bank\'s ids: institution 5571, account ending 7741.', false)
            ->assertSee('Forget these ids')
            ->assertSee("An account is archived when it's settled:", false);

        $this->put(route('accounts.update', $visa), [
            'name' => 'Travel Visa', 'kind' => 'credit', 'opened_on' => '2026-09-30', 'opening' => '574.91',
            'opening_sign' => 'owe', 'institution' => 'Lakeshore Bank', 'last4' => '7741',
        ])->assertRedirect(route('accounts.show', $visa));
        $this->assertSame('Travel Visa', $visa->refresh()->name);

        // An opening date after transactions would count them twice: refused, with the reason.
        $this->put(route('accounts.update', $visa), [
            'name' => 'Travel Visa', 'kind' => 'credit', 'opened_on' => '2026-10-10', 'opening' => '574.91', 'opening_sign' => 'owe',
        ])->assertSessionHasErrors('form');

        $this->post(route('accounts.forget-ids', $visa))->assertRedirect(route('accounts.edit', $visa));
        $this->assertSame(0, AccountOfxId::query()->where('account_id', $visa->id)->count());
    }

    public function test_archiving_an_account_with_a_balance_asks_for_the_day_it_closed(): void
    {
        $this->buildTheHousehold();
        $visa = $this->accounts['visa'];

        $this->get(route('accounts.edit', $visa))->assertSee('Its balance today is <strong class="amount">'."\u{2212}\$1,284.57</strong>. An account is archived when it's settled:", false)
            ->assertSee('name="closed_on"', false);

        $this->post(route('accounts.archive', $visa))->assertSessionHasErrors('closed_on');
        $this->assertFalse($visa->refresh()->isArchived());

        $this->post(route('accounts.archive', $visa), ['closed_on' => now()->format('Y-m-d')])->assertRedirect(route('accounts.index'));
        $this->assertTrue($visa->refresh()->isArchived());
        $this->get(route('accounts.index'))->assertSee('Archived Travel Rewards Visa.')->assertSee('Archived accounts (3)');
        $this->get(route('home'))->assertSee("\u{2212}\$318.40")->assertDontSee('Travel Rewards Visa');

        $this->post(route('accounts.restore', $visa))->assertRedirect(route('accounts.show', $visa));
        $this->assertFalse($visa->refresh()->isArchived());
    }

    public function test_only_an_account_with_no_transactions_can_be_deleted(): void
    {
        $this->buildTheHousehold();

        $this->get(route('accounts.edit', $this->accounts['chk']))->assertSee('Archive account')->assertDontSee('Delete account');
        $this->delete(route('accounts.destroy', $this->accounts['chk']))->assertSessionHasErrors('form');
        $this->assertTrue(Account::query()->whereKey($this->accounts['chk']->id)->exists());

        $empty = Account::query()->create(['name' => 'Spare', 'kind' => AccountKind::Savings, 'opening_balance_minor' => 0, 'opening_date' => '2026-09-30']);
        $this->get(route('accounts.edit', $empty))->assertSee('Delete account');
        $this->delete(route('accounts.destroy', $empty))->assertRedirect(route('accounts.index'));
        $this->assertFalse(Account::query()->whereKey($empty->id)->exists());
        $this->assertGreaterThan(0, Transaction::query()->where('account_id', $this->accounts['chk']->id)->count());
    }
}

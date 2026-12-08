<?php

namespace Tests\Feature\Accounts;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Models\Account;
use App\Models\Goal;
use App\Models\PlannedItem;
use App\Money\Money;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Goals\GoalService;
use App\Support\KeepException;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.4: an account with no transactions can be deleted, unless something
 * of 0.4's holds it. The database refuses to delete an account a goal names
 * or a one-time expected item is in or into (restrict keys); Keep says so
 * first, in words, and what to do instead, as it does for a debt plan's
 * accounts (step 9). Attachments can't hold an account this way: they hang
 * off transactions, and an account with transactions is never deleted.
 */
class AccountDeletionTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_an_account_holding_a_goals_money_is_not_deleted_and_says_why(): void
    {
        $savings = $this->account('Trip Savings', AccountKind::Savings, '0.00', '2026-10-01');
        $goal = app(GoalService::class)->add(['name' => 'San Diego trip', 'target' => Money::of('1500'), 'money' => Goal::EARMARK, 'account_id' => $savings->id]);

        $this->assertRefused($savings, "Trip Savings holds the money of a goal (San Diego trip), so it can't be deleted. Archive it instead: the goal stays and says the account is archived. Or change or delete the goal first.");

        // Through the page: the same words, no error page.
        $this->from(route('accounts.edit', $savings))->delete(route('accounts.destroy', $savings))
            ->assertRedirect(route('accounts.edit', $savings))
            ->assertSessionHasErrors(['form' => "Trip Savings holds the money of a goal (San Diego trip), so it can't be deleted. Archive it instead: the goal stays and says the account is archived. Or change or delete the goal first."]);
        $this->assertNotNull($savings->fresh());

        // With the goal gone, it can be.
        $goal->delete();
        app(AccountService::class)->delete($savings);
        $this->assertNull(Account::query()->find($savings->id));
    }

    public function test_an_account_with_a_one_time_item_in_it_is_not_deleted_and_says_why(): void
    {
        $checking = $this->account('Spare Checking', AccountKind::Checking, '0.00', '2026-10-01');
        app(PlannedItems::class)->add(['date' => '2026-11-18', 'account_id' => $checking->id, 'amount' => Money::of('-212'), 'name' => 'Car registration']);

        $this->assertRefused($checking, "Spare Checking has a one-time expected item (Car registration, Nov 18, 2026), so it can't be deleted. Delete the item in Budget › Bills first, or archive the account instead.");

        $this->from(route('accounts.edit', $checking))->delete(route('accounts.destroy', $checking))
            ->assertRedirect(route('accounts.edit', $checking))
            ->assertSessionHasErrors('form');
        $this->assertNotNull($checking->fresh());

        PlannedItem::query()->delete();
        app(AccountService::class)->delete($checking);
        $this->assertNull(Account::query()->find($checking->id));
    }

    public function test_an_account_a_one_time_transfer_goes_into_is_not_deleted_and_says_why(): void
    {
        $checking = $this->account('Everyday Checking', AccountKind::Checking, '500.00', '2026-10-01');
        $savings = $this->account('New Savings', AccountKind::Savings, '0.00', '2026-10-01');
        app(PlannedItems::class)->add(['date' => '2026-12-01', 'account_id' => $checking->id, 'amount' => Money::of('-100'), 'name' => 'To savings', 'transfer_account_id' => $savings->id]);

        $this->assertRefused($savings, "New Savings has a one-time expected item (To savings, Dec 1, 2026), so it can't be deleted. Delete the item in Budget › Bills first, or archive the account instead.");
        $this->assertNotNull($savings->fresh());
    }

    private function assertRefused(Account $account, string $message): void
    {
        try {
            app(AccountService::class)->delete($account);
            $this->fail('The account was deleted.');
        } catch (KeepException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertNotNull($account->fresh());
    }
}

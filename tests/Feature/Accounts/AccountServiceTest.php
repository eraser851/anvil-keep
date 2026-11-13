<?php

namespace Tests\Feature\Accounts;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Imports\Ofx\OfxAccountRef;
use App\Models\AccountOfxId;
use App\Money\Money;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

class AccountServiceTest extends TestCase
{
    use RunsOnEngines;

    private function accounts(): AccountService
    {
        return app(AccountService::class);
    }

    public function test_an_account_has_its_details_and_an_opening_balance(): void
    {
        $visa = $this->accounts()->add('  Travel  Rewards Visa ', AccountKind::Credit, Money::of('-912.40'), '2026-01-01', 'Lakeshore Bank', '7741');

        $this->assertSame('Travel Rewards Visa', $visa->name);
        $this->assertSame(AccountKind::Credit, $visa->kind);
        $this->assertSame('-912.40', $visa->openingBalance()->toPlainString());
        $this->assertSame('2026-01-01', $visa->opening_date->format('Y-m-d'));
        $this->assertSame(['Lakeshore Bank', '7741'], [$visa->institution, $visa->last_four]);

        $entry = History::of('account', $visa->id)->first();
        $this->assertSame(Action::ACCOUNT_ADDED, $entry->action);
        $this->assertSame('-912.40', $entry->new_values['opening_balance']);
    }

    public function test_only_the_last_four_digits_are_taken(): void
    {
        foreach (['12345', '12a4', '9999000011117741'] as $digits) {
            try {
                $this->accounts()->add('Card '.$digits, AccountKind::Credit, Money::zero(), '2026-01-01', null, $digits);
                $this->fail("{$digits} was taken as the last four digits.");
            } catch (KeepException $e) {
                $this->assertStringContainsString('Enter only the last four digits', $e->getMessage());
            }
        }
    }

    public function test_names_are_needed_and_not_repeated(): void
    {
        $this->accounts()->add('Everyday Checking', AccountKind::Checking, Money::zero(), '2026-01-01');

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage('You already have an account called EVERYDAY checking.');

        $this->accounts()->add('EVERYDAY checking', AccountKind::Checking, Money::zero(), '2026-01-01');
    }

    public function test_changes_are_kept_with_what_they_were(): void
    {
        $account = $this->accounts()->add('Savings', AccountKind::Savings, Money::of('100'), '2026-01-01');
        $this->accounts()->update($account, ['name' => 'Joint Savings', 'opening_balance' => Money::of('9000')]);

        $entry = History::of('account', $account->id)->first();
        $this->assertSame(Action::ACCOUNT_EDITED, $entry->action);
        $this->assertSame(['name' => 'Savings', 'opening_balance' => '100.00'], $entry->old_values);
        $this->assertSame(['name' => 'Joint Savings', 'opening_balance' => '9000.00'], $entry->new_values);
    }

    public function test_the_opening_date_cannot_move_past_a_transaction(): void
    {
        $account = $this->accounts()->add('Checking', AccountKind::Checking, Money::of('100'), '2026-09-30');
        app(TransactionService::class)->add($account, '2026-10-03', Money::of('-5'), 'Coffee');

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage('1 transaction is on or before October 5, 2026');

        $this->accounts()->update($account, ['opening_date' => '2026-10-05']);
    }

    public function test_archiving_an_account_with_a_balance_asks_for_the_day_it_closed(): void
    {
        // KM20, as Keep 0.3's plan decision W3 changed it: the day it closed instead of a confirmation.
        $card = $this->accounts()->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-1284.57'), '2026-09-30');

        $this->assertSame("It still has a balance. Its balance is \u{2212}\$1,284.57. Enter the day it closed: it counts in what you owe up to that day, and is left out from then on.", $this->accounts()->archiveWarning($card));

        try {
            $this->accounts()->archive($card);
            $this->fail('An account with a balance was archived without the day it closed.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('Enter the day it closed', $e->getMessage());
        }

        $this->assertSame('$1,284.57', app(Balances::class)->home('2026-10-24')->owe->format());

        $this->accounts()->archive($card, '2026-10-20');
        $this->assertTrue($card->refresh()->isArchived());
        $this->assertSame('$0.00', app(Balances::class)->home('2026-10-24')->owe->format());
        $this->assertSame('$1,284.57', app(Balances::class)->home('2026-10-19')->owe->format());

        $this->accounts()->restore($card);
        $this->assertFalse($card->refresh()->isArchived());
        $this->assertNull($card->closed_on);
        $this->assertSame([Action::ACCOUNT_RESTORED, Action::ACCOUNT_ARCHIVED], History::of('account', $card->id)->take(2)->pluck('action')->all());
    }

    public function test_an_account_with_no_balance_is_archived_without_a_warning(): void
    {
        $old = $this->accounts()->add('College checking', AccountKind::Checking, Money::zero(), '2026-01-01');

        $this->assertNull($this->accounts()->archiveWarning($old));
        $this->assertTrue($this->accounts()->archive($old)->isArchived());
    }

    public function test_an_archived_account_takes_no_new_transactions(): void
    {
        $old = $this->accounts()->add('College checking', AccountKind::Checking, Money::zero(), '2026-01-01');
        $this->accounts()->archive($old);

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage('College checking is archived. Restore it');

        app(TransactionService::class)->add($old, '2026-02-01', Money::of('-1'), 'Anything');
    }

    public function test_only_an_account_with_no_transactions_can_be_deleted(): void
    {
        $empty = $this->accounts()->add('Typo account', AccountKind::Other, Money::zero(), '2026-01-01');
        $used = $this->accounts()->add('Wallet cash', AccountKind::Cash, Money::of('60'), '2026-01-01');
        app(TransactionService::class)->add($used, '2026-02-01', Money::of('-12'), 'Lunch');

        $this->accounts()->delete($empty);
        $this->assertNull($empty->fresh());
        $this->assertSame(Action::ACCOUNT_DELETED, History::of('account', $empty->id)->first()->action);

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage("Wallet cash holds 1 transaction, so it can't be deleted. Archive it instead");

        $this->accounts()->delete($used);
    }

    public function test_ofx_ids_are_remembered_for_one_account_and_can_be_forgotten(): void
    {
        $visa = $this->accounts()->add('Travel Rewards Visa', AccountKind::Credit, Money::zero(), '2026-01-01');
        $other = $this->accounts()->add('Other card', AccountKind::Credit, Money::zero(), '2026-01-01');
        $ref = new OfxAccountRef(OfxAccountRef::CARD, '5571', 'Lakeshore Bank', null, '9999 0000 1111 7741', 'CREDITCARD');

        $this->accounts()->rememberOfxIds($other, $ref);
        $this->accounts()->rememberOfxIds($visa, $ref);

        $ids = AccountOfxId::query()->sole();
        $this->assertSame($visa->id, $ids->account_id);
        $this->assertSame(['5571', 'Lakeshore Bank', '7741'], [$ids->institution_id, $ids->institution_name, $ids->last_four]);
        $this->assertDatabaseMissing('account_ofx_ids', ['account_key' => '9999000011117741']);

        $this->assertSame(1, $this->accounts()->forgetOfxIds($visa));
        $this->assertSame(0, AccountOfxId::query()->count());
    }
}

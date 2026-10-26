<?php

namespace Tests\Feature\Screens;

use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Money;
use App\Transactions\TransactionService;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * A transaction (plan item 5; mockup screens 8 to 12): adding one by hand
 * (KM14), editing it with its history (K4), deleting it with a confirm (KM15),
 * adding a transfer as a linked pair, and marking one as a transfer with the
 * other side Keep finds (KM16).
 */
class TransactionScreensTest extends TestCase
{
    use BuildsTheHousehold;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => 'not-a-real-password-1']));
        $this->buildTheHousehold();
    }

    public function test_adding_money_out_and_money_in(): void
    {
        $cash = $this->accounts['cash'];
        $groceries = $this->category('Food › Groceries');

        $this->get(route('transactions.create', ['account' => $cash->id]))->assertOk()
            ->assertSee('Money in or out')->assertSee('Transfer')
            ->assertSee('A minus sign typed here also means money out.')
            ->assertSee('Leave it for later');

        $this->post(route('transactions.store'), [
            'account' => $cash->id, 'date' => '2026-10-24', 'direction' => 'out', 'amount' => '12.50',
            'payee' => 'Corner bakery', 'category' => $groceries->id, 'memo' => '', 'again' => '1',
        ])->assertRedirect(route('transactions.create', ['account' => $cash->id]))
            ->assertSessionHas('status', "Added Corner bakery: \u{2212}\$12.50 in Wallet cash.");

        $bakery = Transaction::query()->where('payee', 'Corner bakery')->sole();
        $this->assertSame(-1250, $bakery->amount_minor);
        $this->assertSame(Transaction::TYPED, $bakery->source);

        // A typed minus means money out whatever is ticked (KM14); money in is stored plus.
        $this->post(route('transactions.store'), ['account' => $cash->id, 'date' => '2026-10-24', 'direction' => 'in', 'amount' => '-3.00', 'payee' => 'Parking meter'])
            ->assertRedirect(route('accounts.show', $cash));
        $this->assertSame(-300, Transaction::query()->where('payee', 'Parking meter')->value('amount_minor'));

        $this->post(route('transactions.store'), ['account' => $cash->id, 'date' => '2026-10-24', 'direction' => 'in', 'amount' => '20', 'payee' => 'Lemonade stand']);
        $this->assertSame(2000, Transaction::query()->where('payee', 'Lemonade stand')->value('amount_minor'));
    }

    public function test_the_form_refuses_what_it_cannot_keep_exactly(): void
    {
        $cash = $this->accounts['cash'];

        $this->post(route('transactions.store'), ['account' => $cash->id, 'date' => '2026-10-24', 'direction' => 'out', 'amount' => '12.345', 'payee' => 'Bakery'])
            ->assertSessionHasErrors(['amount' => '"12.345" has more than 2 digits after the decimal point.']);
        $this->post(route('transactions.store'), ['account' => $cash->id, 'date' => '2026-10-24', 'direction' => 'out', 'amount' => '0', 'payee' => 'Bakery'])
            ->assertSessionHasErrors('amount');
        $this->post(route('transactions.store'), ['account' => $cash->id, 'date' => '2026-09-30', 'direction' => 'out', 'amount' => '5', 'payee' => 'Bakery'])
            ->assertSessionHasErrors('form');
        $this->post(route('transactions.store'), ['account' => $cash->id, 'date' => '2026-10-24', 'direction' => 'out', 'amount' => '5', 'payee' => ''])
            ->assertSessionHasErrors(['payee' => 'Enter a payee: who you paid, or who paid you.']);

        $this->assertSame(0, Transaction::query()->where('payee', 'Bakery')->count());
    }

    public function test_editing_costco_shows_where_it_came_from_and_its_history(): void
    {
        $costco = Transaction::query()->where('payee', 'Costco')->sole();

        $this->get(route('transactions.edit', $costco))->assertOk()
            ->assertSee('<h1>Costco</h1>', false)
            ->assertSee('value="213.58"', false)
            ->assertSee('COSTCO WHSE #0123 SAN LEANDRO CA')
            ->assertSee('October 24, 2026 at 9:41 AM, from', false)
            ->assertSee('northfield-checking-oct-2026.csv</a>, row 35', false)
            ->assertSeeInOrder([
                'Changes to this transaction',
                'Oct 24, 2026, 10:12 AM', 'Dana Moreno', 'Memo set to <q>Groceries and a new kettle</q>.',
                'Oct 24, 2026, 10:09 AM', 'Payee changed from <q>COSTCO WHSE #0123 SAN LEANDRO CA</q> to <q>Costco</q>.',
                'Oct 24, 2026, 10:02 AM', 'Category set to Food › Groceries, with 6 other transactions at once.',
                'Oct 24, 2026, 9:41 AM', 'Imported from', 'northfield-checking-oct-2026.csv</a> (row 35) into Everyday Checking: −$213.58 on October 18, 2026.',
            ], false)
            ->assertSee('Mark as a transfer')
            ->assertSee('Delete this transaction');
    }

    public function test_categorizing_one_at_a_time_and_every_change_is_kept(): void
    {
        $venmo = Transaction::query()->where('payee', 'VENMO CASHOUT PPD ID 5264681992')->sole();
        $gifts = $this->category('Income › Gifts received');

        $this->put(route('transactions.update', $venmo), [
            'account' => $venmo->account_id, 'date' => '2026-10-17', 'direction' => 'in', 'amount' => '45.00',
            'payee' => 'Venmo from Alex', 'category' => $gifts->id, 'memo' => 'Concert tickets back',
        ])->assertRedirect(route('transactions.edit', $venmo));

        $venmo->refresh();
        $this->assertSame($gifts->id, $venmo->category_id);
        $this->assertSame('Venmo from Alex', $venmo->payee);
        $this->assertSame(4500, $venmo->amount_minor);

        $this->get(route('transactions.edit', $venmo))->assertSeeInOrder([
            'Saved the changes.',
            'Payee changed from <q>VENMO CASHOUT PPD ID 5264681992</q> to <q>Venmo from Alex</q>.',
            'Memo set to <q>Concert tickets back</q>.',
            'Category set to Income › Gifts received.',
        ], false);

        $this->get(route('spending'))->assertSee('Only uncategorized (3)');
    }

    public function test_deleting_shows_the_balance_before_and_after_and_remembers_an_imported_row(): void
    {
        $costco = Transaction::query()->where('payee', 'Costco')->sole();

        $this->get(route('transactions.delete', $costco))->assertOk()
            ->assertSee('Delete this transaction?')
            ->assertSee('Everyday Checking\'s balance goes from <strong class="amount">$4,218.36</strong> to <strong class="amount">$4,431.94</strong>.', false)
            ->assertSee('It came from an import')
            ->assertSee('northfield-checking-oct-2026.csv, imported October 24, 2026');

        $this->delete(route('transactions.destroy', $costco))->assertRedirect(route('accounts.show', $this->accounts['chk']));

        $this->assertFalse(Transaction::query()->whereKey($costco->id)->exists());
        $this->assertSame(1, RememberedDeletion::query()->where('bank_text', 'COSTCO WHSE #0123 SAN LEANDRO CA')->count());
        $this->get(route('accounts.show', $this->accounts['chk']))->assertSee('Deleted Costco.')->assertSee('$4,431.94');
    }

    public function test_adding_a_transfer_adds_a_linked_pair(): void
    {
        $chk = $this->accounts['chk'];
        $sav = $this->accounts['sav'];

        $this->get(route('transfers.create'))->assertOk()->assertSee('A transfer moves money between two of your own accounts.');

        $this->post(route('transfers.store'), ['from' => $chk->id, 'to' => $sav->id, 'date' => '2026-10-24', 'amount' => '250.00', 'memo' => 'Saving for the trip'])
            ->assertRedirect(route('accounts.show', $chk))
            ->assertSessionHas('status', 'Added a transfer of $250.00 from Everyday Checking to Joint Savings.');

        $out = Transaction::query()->where('account_id', $chk->id)->where('amount_minor', -25000)->sole();
        $in = Transaction::query()->where('account_id', $sav->id)->where('amount_minor', 25000)->sole();
        $this->assertSame($in->id, $out->transfer_peer_id);
        $this->assertSame($out->id, $in->transfer_peer_id);

        // Never money in or out: October's totals are the same.
        $this->get(route('spending'))->assertSee('$6,424.48')->assertSee('$5,152.23');

        $this->post(route('transfers.store'), ['from' => $chk->id, 'to' => $chk->id, 'date' => '2026-10-24', 'amount' => '5'])
            ->assertSessionHasErrors(['to' => 'A transfer goes between two different accounts.']);
    }

    public function test_marking_a_transfer_links_the_other_side_keep_finds(): void
    {
        $chk = $this->accounts['chk'];
        $visa = $this->accounts['visa'];
        $card = $this->category('Bills › Utilities');
        $payment = app(TransactionService::class)->add($chk, '2026-10-24', Money::of('-75.00'), 'CARD PAYMENT', $card->id);
        $other = app(TransactionService::class)->add($visa, '2026-10-24', Money::of('75.00'), 'THANK YOU');

        $this->get(route('transactions.transfer', $payment))->assertOk()->assertSee('Where did the money go?')->assertDontSee('Link it with');

        $this->get(route('transactions.transfer', [$payment, 'to' => $visa->id]))->assertOk()
            ->assertSee('Keep looked in Travel Rewards Visa for the same amount, the other way, within 5 days.')
            ->assertSee('Link it with +$75.00 on Oct 24, 2026, “THANK YOU”', false)
            ->assertSee('The closest match: same amount, the same day.')
            ->assertSee('Add the other side: +$75.00 on Oct 24, 2026 in Travel Rewards Visa');

        $this->post(route('transactions.transfer.store', $payment), ['to' => $visa->id, 'other' => 'link:'.$other->id])
            ->assertRedirect(route('transactions.edit', $payment));

        $this->assertSame($other->id, $payment->refresh()->transfer_peer_id);
        $this->assertNull($payment->category_id);

        $this->get(route('transactions.edit', $payment))->assertSee('A transfer to Travel Rewards Visa')->assertSee('Unlink the transfer')
            ->assertSee('Marked as a transfer with Travel Rewards Visa.');

        $this->post(route('transactions.unlink', $payment))->assertRedirect(route('transactions.edit', $payment));
        $this->assertNull($payment->refresh()->transfer_peer_id);
        $this->assertNull($other->refresh()->transfer_peer_id);
    }

    public function test_marking_a_transfer_can_add_the_other_side_and_unlinking_removes_it(): void
    {
        $chk = $this->accounts['chk'];
        $hsa = $this->accounts['hsa'];
        $payment = app(TransactionService::class)->add($chk, '2026-10-24', Money::of('-40.00'), 'HSA CONTRIBUTION');

        $this->post(route('transactions.transfer.store', $payment), ['to' => $hsa->id, 'other' => 'add'])->assertRedirect(route('transactions.edit', $payment));

        $side = Transaction::query()->whereKey($payment->refresh()->transfer_peer_id)->sole();
        $this->assertSame(Transaction::OTHER_SIDE, $side->source);
        $this->assertSame(4000, $side->amount_minor);
        $this->assertSame($hsa->id, $side->account_id);

        $this->post(route('transactions.unlink', $side))->assertRedirect(route('accounts.show', $hsa));
        $this->assertFalse(Transaction::query()->whereKey($side->id)->exists());
        $this->assertNull($payment->refresh()->transfer_peer_id);
    }
}

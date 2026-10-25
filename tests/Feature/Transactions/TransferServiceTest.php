<?php

namespace Tests\Feature\Transactions;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

class TransferServiceTest extends TestCase
{
    use RunsOnEngines;

    private Account $checking;

    private Account $card;

    protected function setUp(): void
    {
        parent::setUp();
        app(CategoryService::class)->installStarterSet();
        $this->checking = app(AccountService::class)->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');
        $this->card = app(AccountService::class)->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-574.91'), '2026-09-30');
    }

    private function transfers(): TransferService
    {
        return app(TransferService::class);
    }

    private function imported(Account $account, string $date, string $amount, string $text): Transaction
    {
        return Transaction::query()->create([
            'account_id' => $account->id,
            'date' => $date,
            'amount_minor' => Money::of($amount)->minor(),
            'payee' => $text,
            'bank_text' => $text,
            'source' => Transaction::IMPORTED,
        ]);
    }

    public function test_a_transfer_is_two_linked_sides_that_move_both_balances(): void
    {
        $savings = app(AccountService::class)->add('Joint Savings', AccountKind::Savings, Money::of('12250'), '2026-09-30');

        $out = $this->transfers()->add($this->checking, $savings, '2026-10-24', Money::of('250'), 'Saving for the trip');
        $in = $out->peer;

        $this->assertSame([-25000, 25000], [$out->amount_minor, $in->amount_minor]);
        $this->assertSame([$in->id, $out->id], [$out->transfer_peer_id, $in->transfer_peer_id]);
        $this->assertSame(['Transfer to Joint Savings', 'Transfer from Everyday Checking'], [$out->payee, $in->payee]);
        $this->assertSame('Saving for the trip', $in->memo);
        $this->assertSame('$2,796.32', app(Balances::class)->current($this->checking)->format());
        $this->assertSame('$12,500.00', app(Balances::class)->current($savings)->format());

        // Never money in or out (KM1).
        $month = app(Balances::class)->spendingMonth(2026, 10);
        $this->assertTrue($month->totalIn->isZero());
        $this->assertTrue($month->totalOut->isZero());
        $this->assertSame(0, app(Balances::class)->needCategory());
    }

    public function test_the_other_side_is_found_within_five_days_closest_first(): void
    {
        // KM16: the card payment from checking, and the card's side one day later.
        $payment = $this->imported($this->checking, '2026-10-20', '-500.00', 'LAKESHORE BANK CC PAYMENT ONLINE PMT');
        $closest = $this->imported($this->card, '2026-10-21', '500.00', 'PAYMENT THANK YOU');
        $farther = $this->imported($this->card, '2026-10-17', '500.00', 'PAYMENT THANK YOU');
        $this->imported($this->card, '2026-10-26', '500.00', 'TOO LATE');
        $this->imported($this->card, '2026-10-21', '-500.00', 'SAME WAY ROUND');
        $this->imported($this->card, '2026-10-20', '499.99', 'NOT THE SAME AMOUNT');

        $candidates = $this->transfers()->candidates($payment, $this->card);

        $this->assertSame([$closest->id, $farther->id], $candidates->pluck('id')->all());
        $this->assertTrue($this->transfers()->candidates($payment, $this->checking)->isEmpty());
    }

    public function test_linking_clears_the_categories_and_records_both_sides(): void
    {
        $groceries = Category::query()->where('name', 'Groceries')->firstOrFail();
        $payment = $this->imported($this->checking, '2026-10-20', '-500.00', 'LAKESHORE BANK CC PAYMENT ONLINE PMT');
        $other = $this->imported($this->card, '2026-10-21', '500.00', 'PAYMENT THANK YOU');
        app(TransactionService::class)->edit($other, ['category_id' => $groceries->id]);

        $this->transfers()->link($payment, $other);

        $this->assertSame($other->id, $payment->refresh()->transfer_peer_id);
        $this->assertNull($other->refresh()->category_id);
        $entry = History::of('transaction', $other->id)->first();
        $this->assertSame(Action::TRANSFER_LINKED, $entry->action);
        $this->assertSame('Food › Groceries', $entry->old_values['category']);
        $this->assertSame($entry->batch, History::of('transaction', $payment->id)->first()->batch);

        // Linked ones are no longer offered.
        $this->assertTrue($this->transfers()->candidates($payment->refresh(), $this->card)->isEmpty());
    }

    public function test_only_opposite_amounts_in_two_accounts_can_be_linked(): void
    {
        $a = $this->imported($this->checking, '2026-10-20', '-500.00', 'A');
        $b = $this->imported($this->card, '2026-10-21', '400.00', 'B');
        $c = $this->imported($this->checking, '2026-10-21', '500.00', 'C');

        foreach ([[$a, $b, 'must be the same amount'], [$a, $c, 'different accounts']] as [$first, $second, $reason]) {
            try {
                $this->transfers()->link($first, $second);
                $this->fail("Linked although {$reason}.");
            } catch (KeepException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function test_marking_with_a_new_other_side_and_unlinking_it(): void
    {
        $loan = app(AccountService::class)->add('Car loan', AccountKind::Loan, Money::of('-15261.66'), '2026-09-30');
        $payment = $this->imported($this->checking, '2026-10-14', '-389.47', 'NORTHFIELD LOAN PMT 5508');

        $this->transfers()->markWithNewSide($payment, $loan, 'Payment from Everyday Checking');
        $side = $payment->refresh()->peer;

        $this->assertSame([Transaction::OTHER_SIDE, 38947, '2026-10-14', 'Payment from Everyday Checking'], [$side->source, $side->amount_minor, $side->date->format('Y-m-d'), $side->payee]);
        $this->assertSame("\u{2212}\$14,872.19", app(Balances::class)->current($loan)->format());

        // Unlinking takes away the side Keep added; the bank's side stays and needs a category.
        $this->transfers()->unlink($payment);

        $this->assertNull($side->fresh());
        $this->assertFalse($payment->refresh()->isTransfer());
        $this->assertSame(1, app(Balances::class)->needCategory());
        $this->assertSame("\u{2212}\$15,261.66", app(Balances::class)->current($loan)->format());
    }

    public function test_deleting_one_side_of_a_transfer(): void
    {
        $savings = app(AccountService::class)->add('Joint Savings', AccountKind::Savings, Money::zero(), '2026-09-30');
        $out = $this->transfers()->add($this->checking, $savings, '2026-10-04', Money::of('400'));
        $in = $out->peer;

        // The side Keep added goes with it.
        app(TransactionService::class)->delete($out);
        $this->assertNull($in->fresh());

        // Between two sides from the banks, the other one stays, unlinked.
        $a = $this->imported($this->checking, '2026-10-20', '-500.00', 'A');
        $b = $this->imported($this->card, '2026-10-21', '500.00', 'B');
        $this->transfers()->link($a, $b);
        app(TransactionService::class)->delete($a->refresh());

        $this->assertFalse($b->refresh()->isTransfer());
        $this->assertSame(Action::TRANSFER_UNLINKED, History::of('transaction', $b->id)->first()->action);
    }
}

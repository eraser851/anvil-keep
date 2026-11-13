<?php

namespace Tests\Feature\Fixes;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Imports\ImportRequest;
use App\Imports\PendingImports;
use App\Models\Account;
use App\Models\Rule;
use App\Models\Transaction;
use App\Money\Money;
use App\Rules\RuleService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.7: a rule that would make a transfer with a transaction
 * that can't be one (a split one, here the card's side) skips it. The row
 * still imports, and the review says why. It used to stop the whole import.
 */
class RuleTransferSkipTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_split_other_side_is_skipped_and_the_row_imports(): void
    {
        [$checking, $card, $request] = $this->household();

        $import = $this->imports()->commit($request);

        $this->assertSame(2, $import->added_count);
        $payment = Transaction::query()->where('bank_text', 'CARD PAYMENT THANK YOU')->sole();
        $this->assertFalse($payment->isTransfer());
        $this->assertSame(0, Transaction::query()->whereNotNull('transfer_peer_id')->count());
        $this->assertSame(3, Transaction::query()->count(), 'no other side was added either');
    }

    public function test_the_review_says_why_the_transfer_is_not_made(): void
    {
        [$checking, $card, $request] = $this->household();
        $token = app(PendingImports::class)->put('statement.ofx', $request->bytes, $checking->id, 1);

        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('The rule\'s transfer to Fuel card isn\'t made: Fuel card&#039;s +$500.00 on Mar 9 is split into categories, and a transfer takes none. The row is imported as it is.', false)
            ->assertDontSee('Rules set  <span', false);
    }

    public function test_an_ordinary_other_side_is_still_linked(): void
    {
        $checking = $this->account('Main checking');
        $card = app(AccountService::class)->add('Fuel card', AccountKind::Credit, Money::of('-500'), '2026-01-31');
        $this->typed($card, '2026-03-09', '500.00', 'Payment received');
        app(RuleService::class)->add(['match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'CARD PAYMENT', 'set_transfer_account_id' => $card->id]);

        $this->imports()->commit($this->ofx($checking, [['2026-03-10', '-500.00', 'CARD PAYMENT THANK YOU', 'P1']]));

        $this->assertTrue(Transaction::query()->where('bank_text', 'CARD PAYMENT THANK YOU')->sole()->isTransfer());
    }

    /** @return array{0: Account, 1: Account, 2: ImportRequest} */
    private function household(): array
    {
        $fuel = $this->starter('Transportation › Fuel');
        $gifts = $this->starter('Giving › Gifts');
        $checking = $this->account('Main checking');
        $card = app(AccountService::class)->add('Fuel card', AccountKind::Credit, Money::of('-500'), '2026-01-31');

        // The card's side of the payment, typed and split by hand.
        $side = $this->typed($card, '2026-03-09', '500.00', 'Payment received');
        app(SplitService::class)->split($side, [new SplitLine($fuel->id, Money::of('300')), new SplitLine($gifts->id, Money::of('200'))]);

        app(RuleService::class)->add(['match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'CARD PAYMENT', 'set_transfer_account_id' => $card->id]);

        return [$checking, $card, $this->ofx($checking, [['2026-03-10', '-500.00', 'CARD PAYMENT THANK YOU', 'P1'], ['2026-03-11', '-20.00', 'CORNER CAFE', 'P2']])];
    }
}

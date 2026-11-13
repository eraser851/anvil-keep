<?php

namespace Tests\Feature\Reconcile;

use App\Accounts\AccountKind;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use App\Transactions\TransactionService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, reconciliation (plan decision W6; mockup questions WM1 to WM7),
 * on small made-up households and through the screens: starting, ticking
 * with a button, finishing only at zero, an unfinished one kept and shown,
 * the help with a difference, a missing fee typed by the person, and
 * reconciled transactions that ask before they change and then mark their
 * statement "Changed since". Every step is in the history.
 */
class ReconciliationTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_statement_is_started_ticked_with_a_button_and_finished_only_at_zero(): void
    {
        $account = $this->account('Test checking', AccountKind::Checking, '1000.00', '2026-01-31');
        $rent = $this->typed($account, '2026-02-01', '-800.00', 'Landlord');
        $pay = $this->typed($account, '2026-02-15', '1200.00', 'Employer');
        $late = $this->typed($account, '2026-02-27', '-15.00', 'Corner cafe');
        $this->typed($account, '2026-03-02', '-40.00', 'After the statement');

        $this->get(route('reconcile.create', ['account' => $account->id]))->assertOk()
            ->assertSee('Start with the statement')
            ->assertSee('hasn\'t been reconciled yet', false);

        $this->post(route('reconcile.store'), ['account' => $account->id, 'date' => '2026-02-28', 'balance' => '1,400.00'])->assertRedirect();
        $reconciliation = Reconciliation::query()->sole();
        $this->assertSame([Reconciliation::OPEN, 140000, '2026-02-28'], [$reconciliation->state, $reconciliation->closing_balance_minor, $reconciliation->statement_date->format('Y-m-d')]);

        // The list: not reconciled, on or before the end date, oldest first, as plain check boxes.
        $page = $this->get(route('reconciliations.show', $reconciliation))->assertOk()
            ->assertSeeInOrder(['Landlord', 'Employer', 'Corner cafe'])
            ->assertDontSee('After the statement')
            ->assertSee('0 of 3 ticked')
            ->assertSee('name="ticked[]" value="'.$rent->id.'"', false)
            ->assertSee('Save my ticks')
            ->assertDontSee('Finish: it matches')
            ->getContent();
        // Plain check boxes and a button: no script of its own (WM3).
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/', $page);

        // Two ticked: the difference is what isn't.
        $this->post(route('reconciliations.ticks', $reconciliation), ['ticked' => [$rent->id, $pay->id]])->assertRedirect(route('reconciliations.show', $reconciliation));
        $this->get(route('reconciliations.show', $reconciliation))->assertOk()
            ->assertSee('2 of 3 ticked')
            ->assertSee('$1,400.00')
            ->assertSee('$1,400.00')
            ->assertSee('Difference');
        $this->assertSame(0, app(ReconciliationService::class)->figures($reconciliation)->difference()->minor());

        // Finishing needs exactly zero: tick the cafe as well and it is refused.
        $this->post(route('reconciliations.ticks', $reconciliation), ['ticked' => [$rent->id, $pay->id, $late->id], 'then' => 'finish'])
            ->assertSessionHasErrors(['form' => 'The difference is $15.00. Finishing needs a difference of exactly $0.00.']);
        $this->assertSame(Reconciliation::OPEN, $reconciliation->refresh()->state);

        // Untick it and finish.
        $this->post(route('reconciliations.ticks', $reconciliation), ['ticked' => [$rent->id, $pay->id], 'then' => 'finish'])
            ->assertRedirect(route('accounts.show', $account))
            ->assertSessionHas('status', 'Reconciled.');

        $this->assertSame(Reconciliation::FINISHED, $reconciliation->refresh()->state);
        $this->assertSame(['2026-02-28', '2026-02-28', null], [$rent->refresh()->reconciled_on?->format('Y-m-d'), $pay->refresh()->reconciled_on?->format('Y-m-d'), $late->refresh()->reconciled_on]);

        $this->get(route('accounts.show', $account))->assertOk()
            ->assertSee('Statements reconciled')
            ->assertSee('February 28, 2026')
            ->assertSee('Reconcile the next statement')
            ->assertSee('Started reconciling the statement of Feb 28')
            ->assertSee('Statement of Feb 28 reconciled: $1,400.00, 2 transactions.');

        // Every step, in the history, with the account.
        $this->assertSame(
            [Action::RECONCILIATION_STARTED, Action::RECONCILIATION_TICKED, Action::RECONCILIATION_TICKED, Action::RECONCILIATION_TICKED, Action::RECONCILIATION_FINISHED],
            HistoryEntry::query()->where('subject_type', 'reconciliation')->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame(1, HistoryEntry::query()->where('subject_type', 'reconciliation')->distinct()->count('account_id'));

        // The next statement starts where this one ended, after it.
        $next = app(ReconciliationService::class)->start($account, '2026-03-31', Money::of('1345.00'));
        $this->assertSame('$1,400.00', app(ReconciliationService::class)->startBalance($next)->format());
        $this->assertSame(['Corner cafe', 'After the statement'], app(ReconciliationService::class)->rows($next)->pluck('payee')->all());
    }

    public function test_one_unfinished_per_account_kept_resumed_shown_on_home_and_started_again(): void
    {
        $account = $this->account();
        $coffee = $this->typed($account, '2026-02-03', '-4.50', 'Coffee');
        $service = app(ReconciliationService::class);
        $open = $service->start($account, '2026-02-28', Money::of('-4.50'));
        $service->saveTicks($open, [$coffee->id]);

        // A second one for the same account is refused; the form sends you to the open one.
        $this->post(route('reconcile.store'), ['account' => $account->id, 'date' => '2026-03-31', 'balance' => '0'])
            ->assertSessionHasErrors(['form' => 'The reconciliation of Test checking\'s statement of February 28, 2026 isn\'t finished. Resume it, or start again.']);
        $this->get(route('reconcile.create', ['account' => $account->id]))->assertRedirect(route('reconciliations.show', $open));

        $this->get(route('accounts.show', $account))->assertOk()
            ->assertSee('A reconciliation isn\'t finished.', false)
            ->assertSee('1 of 1 ticked, a difference of $0.00')
            ->assertSee('Resume reconciling');
        $this->get(route('home'))->assertOk()
            ->assertSee('What needs doing')
            ->assertSee("Test checking: the reconciliation of the February statement isn't finished");

        // Start again: set aside, ticks cleared, in the history.
        $this->post(route('reconciliations.restart', $open))->assertRedirect(route('reconcile.create', ['account' => $account->id]));
        $this->assertSame(0, Reconciliation::query()->count());
        $this->assertNull($coffee->refresh()->reconciliation_id);
        $this->assertSame(Action::RECONCILIATION_DISCARDED, HistoryEntry::query()->orderByDesc('id')->first()->action);
        $this->get(route('home'))->assertOk()->assertDontSee('the reconciliation of the February statement');
    }

    public function test_a_cards_balance_is_typed_as_printed_and_the_last_imports_balance_is_offered_not_filled(): void
    {
        $card = $this->account('Test card', AccountKind::Credit, '0', '2026-01-31');
        $request = $this->ofx($card, [['2026-02-05', '-120.00', 'HARDWARE STORE', 'C1'], ['2026-02-09', '-30.25', 'BOOKSHOP', 'C2']]);
        $bytes = str_replace('</BANKTRANLIST>', '</BANKTRANLIST><LEDGERBAL><BALAMT>-150.25</BALAMT><DTASOF>20260210</DTASOF></LEDGERBAL>', $request->bytes);
        $this->imports()->commit($request->with(['bytes' => $bytes, 'fileName' => 'card-feb.qfx']));

        $page = $this->get(route('reconcile.create', ['account' => $card->id]))->assertOk()
            ->assertSee('For a card, type the balance as the statement prints it')
            ->assertSee('A balance from your last import')
            ->assertSee('card-feb.qfx')
            ->assertSee("Use \u{2212}\$150.25 on Feb 10")
            ->getContent();

        // Never filled in without asking: the fields are empty until the link is followed.
        $this->assertStringContainsString('name="balance" type="text" value=""', $page);
        $this->assertStringContainsString(e(route('reconcile.create', ['account' => $card->id, 'date' => '2026-02-10', 'balance' => '150.25'])), $page);
        $this->get(route('reconcile.create', ['account' => $card->id, 'date' => '2026-02-10', 'balance' => '150.25']))->assertOk()
            ->assertSee('value="150.25"', false)
            ->assertSee('value="2026-02-10"', false);

        // Typed as the statement prints it (owed, plus): Keep's own minus.
        $this->post(route('reconcile.store'), ['account' => $card->id, 'date' => '2026-02-10', 'balance' => '150.25'])->assertRedirect();
        $this->assertSame(-15025, Reconciliation::query()->sole()->closing_balance_minor);
    }

    public function test_the_help_names_a_missing_fee_which_the_person_types_and_ticks(): void
    {
        $account = $this->account('Test checking', AccountKind::Checking, '500.00');
        $groceries = $this->typed($account, '2026-02-10', '-60.00', 'Grocer');
        $late = $this->typed($account, '2026-02-27', '-9.00', 'Late lunch');
        $service = app(ReconciliationService::class);
        $reconciliation = $service->start($account, '2026-02-28', Money::of('438.00'));
        $service->saveTicks($reconciliation, [$groceries->id]);

        // Everything but the last days ticked: the help shows itself.
        $this->get(route('reconciliations.show', $reconciliation))->assertOk()
            ->assertSee('What may be missing')
            ->assertSee('Nothing in Keep is $2.00.')
            ->assertSee('Not ticked, near the end date.')
            ->assertSee('Late lunch')
            ->assertSee('Add it and tick it');

        // Keep never adds one by itself.
        $this->assertSame(2, Transaction::query()->count());

        $this->post(route('reconciliations.missing', $reconciliation), ['date' => '2026-02-28', 'payee' => 'Test bank', 'amount' => '-2.00', 'memo' => 'Monthly fee'])
            ->assertRedirect(route('reconciliations.show', $reconciliation));
        $fee = Transaction::query()->where('payee', 'Test bank')->sole();
        $this->assertSame([Transaction::TYPED, -200, 'Monthly fee', $reconciliation->id], [$fee->source, $fee->amount_minor, $fee->memo, $fee->reconciliation_id]);
        $this->assertTrue($service->figures($reconciliation)->matches());
        $this->assertSame(Action::RECONCILIATION_ADDED, HistoryEntry::query()->where('subject_type', 'reconciliation')->orderByDesc('id')->first()->action);
        $this->assertSame(Action::TRANSACTION_ADDED, HistoryEntry::query()->where('subject_type', 'transaction')->where('subject_id', $fee->id)->sole()->action);

        // One dated after the statement can't be on it.
        $this->post(route('reconciliations.missing', $reconciliation), ['date' => '2026-03-01', 'payee' => 'Test bank', 'amount' => '-1.00'])
            ->assertSessionHasErrors('form');

        $this->get(route('reconciliations.show', $reconciliation))->assertOk()->assertSee('Finish: it matches');
        $this->post(route('reconciliations.finish', $reconciliation))->assertRedirect(route('accounts.show', $account));
        $this->assertNull($late->refresh()->reconciled_on);
    }

    public function test_the_help_names_a_duplicate_and_deleting_the_typed_one_comes_back_to_the_list(): void
    {
        $account = $this->account('Test card', AccountKind::Credit);
        $typed = $this->typed($account, '2026-02-14', '-27.23', 'Ice cream');
        $this->imports()->commit($this->ofx($account, [['2026-02-15', '-27.23', 'SQ *ICE CREAM', 'D1']]));
        $imported = Transaction::query()->where('source', Transaction::IMPORTED)->sole();
        $service = app(ReconciliationService::class);
        $reconciliation = $service->start($account, '2026-02-18', Money::of('-27.23'));
        $service->saveTicks($reconciliation, [$typed->id, $imported->id]);

        $here = route('reconciliations.show', $reconciliation);
        $this->get($here)->assertOk()
            ->assertSee('Two ticked rows look like one purchase.')
            ->assertSee('(typed by you)')
            ->assertSee(e(route('transactions.delete', [$typed, 'back' => $here])), false);

        $this->get(route('transactions.delete', [$typed, 'back' => $here]))->assertOk()->assertSee('name="back" value="'.e($here).'"', false);
        $this->delete(route('transactions.destroy', $typed), ['back' => $here])->assertRedirect($here);
        $this->assertTrue($service->figures($reconciliation)->matches());

        // An address elsewhere is not followed.
        $this->delete(route('transactions.destroy', $imported), ['back' => 'https://example.test/'])->assertRedirect(route('accounts.show', $account));
    }

    public function test_a_reconciled_transaction_asks_before_its_amount_date_or_account_changes_then_marks_the_statement(): void
    {
        $account = $this->account('Test checking', AccountKind::Checking, '100.00');
        $other = $this->account('Test savings', AccountKind::Savings);
        $groceries = $this->starter('Food › Groceries');
        $shop = $this->typed($account, '2026-02-18', '-23.53', 'Grocer');
        $service = app(ReconciliationService::class);
        $reconciliation = $service->start($account, '2026-02-20', Money::of('76.47'));
        $service->saveTicks($reconciliation, [$shop->id]);
        $service->finish($reconciliation);

        $form = ['account' => $account->id, 'date' => '2026-02-18', 'direction' => 'out', 'amount' => '32.53', 'payee' => 'Grocer', 'category' => '', 'memo' => ''];

        // Asked first: nothing changes, and the form says why, with both choices.
        $this->put(route('transactions.update', $shop), $form)->assertRedirect(route('transactions.edit', $shop));
        $this->assertSame(-2353, $shop->refresh()->amount_minor);
        $this->get(route('transactions.edit', $shop))->assertOk()
            ->assertSee('This transaction is reconciled.')
            ->assertSee('Change it anyway')
            ->assertSee('Keep it as reconciled')
            ->assertSee('value="32.53"', false);
        $this->assertNull($reconciliation->refresh()->changed_at);

        // A category, payee or memo changes freely.
        $this->put(route('transactions.update', $shop), ['amount' => '23.53', 'category' => $groceries->id, 'memo' => 'Weekly shop'] + $form)->assertRedirect(route('transactions.edit', $shop));
        $this->assertSame([$groceries->id, 'Weekly shop', -2353], [$shop->refresh()->category_id, $shop->memo, $shop->amount_minor]);
        $this->assertNull($reconciliation->refresh()->changed_at);

        // Changed anyway: the statement is marked, and says by how much it is off.
        $this->put(route('transactions.update', $shop), ['reconciled_ok' => '1', 'category' => $groceries->id, 'memo' => 'Weekly shop'] + $form)->assertRedirect(route('transactions.edit', $shop));
        $this->assertSame(-3253, $shop->refresh()->amount_minor);
        $this->assertNotNull($reconciliation->refresh()->changed_at);
        $this->assertSame($shop->id, $reconciliation->changed_transaction_id);
        $this->get(route('accounts.show', $account))->assertOk()
            ->assertSee('A reconciled statement changed.')
            ->assertSee('The statement is now off by $9.00.')
            ->assertSee('Changed since')
            ->assertSee('Reconcile it again')
            ->assertSee("Grocer, Feb 18: amount \u{2212}\$23.53 to \u{2212}\$32.53. Statement of Feb 20 marked <q>Changed since</q>.", false);

        // Reconcile it again: open with its ticks; finished again it is no longer marked.
        $this->post(route('reconciliations.reopen', $reconciliation))->assertRedirect(route('reconciliations.show', $reconciliation));
        $this->assertSame('9.00', $service->figures($reconciliation)->difference()->toPlainString());
        $service->changeStatement($reconciliation, '2026-02-20', Money::of('67.47'));
        $service->finish($reconciliation);
        $this->assertNull($reconciliation->refresh()->changed_at);

        // Moved to another account (after asking): it leaves the statement.
        $this->put(route('transactions.update', $shop), ['reconciled_ok' => '1', 'account' => $other->id] + $form)->assertRedirect();
        $shop->refresh();
        $this->assertSame([$other->id, null, null], [$shop->account_id, $shop->reconciliation_id, $shop->reconciled_on]);
        $this->assertNotNull($reconciliation->refresh()->changed_at);
    }

    public function test_deleting_a_reconciled_transaction_asks_first_and_marks_the_statement(): void
    {
        $account = $this->account('Test checking', AccountKind::Checking, '100.00');
        $shop = $this->typed($account, '2026-02-18', '-20.00', 'Grocer');
        $service = app(ReconciliationService::class);
        $reconciliation = $service->start($account, '2026-02-20', Money::of('80.00'));
        $service->saveTicks($reconciliation, [$shop->id]);
        $service->finish($reconciliation);

        // Straight to the delete: sent to the page that asks.
        $this->delete(route('transactions.destroy', $shop))->assertRedirect(route('transactions.delete', $shop));
        $this->assertNotNull($shop->fresh());

        $this->get(route('transactions.delete', $shop))->assertOk()
            ->assertSee('This transaction is reconciled.')
            ->assertSee('Delete it anyway')
            ->assertSee('Keep it as reconciled');

        $this->delete(route('transactions.destroy', $shop), ['reconciled_ok' => '1'])->assertRedirect(route('accounts.show', $account));
        $this->assertNull($shop->fresh());
        $this->assertNotNull($reconciliation->refresh()->changed_at);
        $this->assertSame('-20.00', $service->figures($reconciliation)->difference()->toPlainString());
        $this->assertSame(Action::RECONCILIATION_CHANGED, HistoryEntry::query()->where('subject_type', 'reconciliation')->orderByDesc('id')->first()->action);
    }

    public function test_undoing_an_import_with_reconciled_rows_marks_the_statement(): void
    {
        $account = $this->account();
        $import = $this->imports()->commit($this->ofx($account, [['2026-02-05', '-12.00', 'BAKERY', 'B1']]));
        $row = Transaction::query()->sole();
        $service = app(ReconciliationService::class);
        $reconciliation = $service->start($account, '2026-02-28', Money::of('-12.00'));
        $service->saveTicks($reconciliation, [$row->id]);
        $service->finish($reconciliation);

        $this->imports()->undo($import);

        $this->assertNotNull($reconciliation->refresh()->changed_at);
        $this->assertSame('-12.00', $service->figures($reconciliation)->difference()->toPlainString());
    }

    public function test_a_statement_ends_after_the_opening_date_and_the_last_finished_one(): void
    {
        $account = $this->account('Test checking', AccountKind::Checking, '0', '2026-01-31');
        $service = app(ReconciliationService::class);

        $this->post(route('reconcile.store'), ['account' => $account->id, 'date' => '2026-01-31', 'balance' => '0'])
            ->assertSessionHasErrors('form');

        $first = $service->start($account, '2026-02-28', Money::zero());
        $service->finish($first);

        $this->post(route('reconcile.store'), ['account' => $account->id, 'date' => '2026-02-28', 'balance' => '0'])
            ->assertSessionHasErrors(['form' => 'Test checking is already reconciled to February 28, 2026. Choose a statement that ends after that day.']);
        $this->post(route('reconcile.store'), ['account' => $account->id, 'date' => '2026-03-31', 'balance' => 'twelve'])
            ->assertSessionHasErrors('balance');
    }

    public function test_an_account_with_only_a_reconciliation_can_still_be_deleted(): void
    {
        $account = $this->account();
        app(ReconciliationService::class)->start($account, '2026-02-28', Money::zero());

        $this->delete(route('accounts.destroy', $account))->assertRedirect(route('accounts.index'));
        $this->assertSame(0, Reconciliation::query()->count());
    }

    public function test_a_transaction_moved_past_the_end_date_leaves_an_unfinished_reconciliation(): void
    {
        $account = $this->account();
        $coffee = $this->typed($account, '2026-02-03', '-4.50', 'Coffee');
        $service = app(ReconciliationService::class);
        $open = $service->start($account, '2026-02-28', Money::of('-4.50'));
        $service->saveTicks($open, [$coffee->id]);

        app(TransactionService::class)->edit($coffee, ['date' => '2026-03-02']);

        $this->assertNull($coffee->refresh()->reconciliation_id);
        $this->assertNull($open->refresh()->changed_at);
    }
}

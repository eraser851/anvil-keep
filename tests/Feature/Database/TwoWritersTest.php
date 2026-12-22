<?php

namespace Tests\Feature\Database;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Categories\CategoryService;
use App\History\Action;
use App\Imports\RowStatus;
use App\Invest\ActivityService;
use App\Invest\Lots;
use App\Models\Account;
use App\Models\DebtPlan;
use App\Models\HistoryEntry;
use App\Models\ImportRow;
use App\Models\PlannedItem;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Money;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Planner;
use App\Plan\Debt\StatementBalance;
use App\Plan\Debt\Terms;
use App\Reconcile\ReconciliationService;
use App\Support\Saving;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people save at the same moment on MySQL or MariaDB, each in a PHP
 * process of its own. The second must wait for the first (App\Support\Saving),
 * read what it wrote, and then go through, or be refused in Keep's own words;
 * never write back what it read too early (MySQL) or be stopped by the
 * database ("Record has changed since last read", MariaDB 11.6.2 and later).
 *
 * SQLite takes its one write lock when a transaction begins, which
 * SqliteWriteLockTest shows, and its test database is in memory, where a
 * second process cannot reach it; so these are skipped there, all but the
 * first, which shows that the second process starts and answers.
 */
class TwoWritersTest extends TestCase
{
    use MakesSmallHouseholds, RunsOnEngines, StartsASecondWriter;

    private function needsAServer(): void
    {
        if ($this->engine() === 'sqlite') {
            $this->markTestSkipped('Two writers on a database server: set ANVIL_TEST_DB to mysql or mariadb.');
        }

        // The person signed in is saved here: theirs is the row a save takes its turn on.
        $this->actingAs(User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => Hash::make('a long test password')]));
    }

    /** @return array{0: Account, 1: int} a brokerage account with $10,000.00 and a security's id */
    private function brokerage(): array
    {
        $account = $this->account('Test brokerage', AccountKind::Brokerage, '10000');
        $security = (int) DB::table('securities')->insertGetId(['symbol' => 'TSTA', 'name' => 'Test security A', 'type' => 'stock', 'scale' => 6]);

        return [$account, $security];
    }

    /** @return array<string, mixed> */
    private static function trade(string $kind, Account $account, int $security, string $date, string $quantity, int $cents): array
    {
        return ['kind' => $kind, 'account_id' => $account->id, 'security_id' => $security, 'date' => $date, 'quantity' => $quantity, 'amount_minor' => $cents];
    }

    private function assertTheLotsAreWhatTheActivityMakes(): void
    {
        $check = app(Lots::class)->verify();

        foreach (['lots', 'pieces'] as $kind) {
            $this->assertSame([], $check[$kind]['missing'], "{$kind} worked out but not stored");
            $this->assertSame([], $check[$kind]['extra'], "{$kind} stored but not worked out");
        }
    }

    public function test_the_second_process_starts_and_answers(): void
    {
        $answer = $this->theSecondWritersAnswer($this->startTheSecondWriter(['do' => 'ping', 'user' => null]));

        $this->assertTrue($answer['ok'], (string) json_encode($answer));
        $this->assertSame($this->engine(), $answer['result']['engine']);
        $this->assertSame(0, $answer['transaction_level']);
    }

    public function test_two_investment_saves_leave_the_lots_all_the_activity_makes(): void
    {
        $this->needsAServer();
        [$account, $security] = $this->brokerage();
        $service = app(ActivityService::class);
        $service->add(self::trade('buy', $account, $security, '2026-03-02', '5', 50000));

        Saving::begin();
        $service->add(self::trade('buy', $account, $security, '2026-03-03', '10', 110000));

        // It sells more than there was before the first save, so it must have read that save's lot.
        $answer = $this->answerAfterCommitting(['do' => 'add_activity', 'fields' => self::trade('sell', $account, $security, '2026-03-04', '12', 150000)]);

        $this->assertTheSecondWriterWentThrough($answer);
        $this->assertSame(3, DB::table('investment_activities')->count());
        $this->assertSame(2, DB::table('lots')->count());
        $this->assertSame(2, DB::table('sale_pieces')->count());
        $this->assertTheLotsAreWhatTheActivityMakes();
    }

    public function test_a_preview_waits_for_a_save_shows_what_it_wrote_and_keeps_nothing(): void
    {
        $this->needsAServer();
        [$account, $security] = $this->brokerage();

        Saving::begin();
        app(ActivityService::class)->add(self::trade('buy', $account, $security, '2026-03-02', '5', 50000));

        $answer = $this->answerAfterCommitting(['do' => 'preview_activity', 'fields' => self::trade('sell', $account, $security, '2026-03-04', '5', 60000)]);

        $result = $this->assertTheSecondWriterWentThrough($answer);
        $this->assertNull($result['error']);
        $this->assertCount(1, $result['pieces']);
        $this->assertSame(1, DB::table('investment_activities')->count());
        $this->assertTheLotsAreWhatTheActivityMakes();
    }

    /**
     * The account is a parent of the activity and of its cash by foreign key:
     * the database looks at the account's row again when they are written.
     */
    public function test_an_activity_added_while_its_account_is_being_edited(): void
    {
        $this->needsAServer();
        [$account, $security] = $this->brokerage();

        Saving::begin();
        app(AccountService::class)->update($account, ['name' => 'Renamed brokerage']);

        $answer = $this->answerAfterCommitting(['do' => 'add_activity', 'fields' => self::trade('buy', $account, $security, '2026-03-02', '5', 50000)]);

        $this->assertTheSecondWriterWentThrough($answer);
        $this->assertSame('Renamed brokerage', $account->refresh()->name);
        $this->assertSame(1, DB::table('investment_activities')->where('account_id', $account->id)->count());
        $this->assertSame([-50000], Transaction::query()->where('account_id', $account->id)->pluck('amount_minor')->all());
        $this->assertTheLotsAreWhatTheActivityMakes();
    }

    public function test_a_skipped_row_kept_twice_at_once_is_kept_once(): void
    {
        $this->needsAServer();
        $account = $this->account();
        $request = $this->ofx($account, [['2026-03-05', '-42.50', 'CORNER GROCER 0042']]);
        $this->imports()->commit($request);
        $import = $this->imports()->commit($request);
        $row = ImportRow::query()->where('import_id', $import->id)->sole();
        $this->assertSame(RowStatus::DUPLICATE_SKIPPED, $row->status);
        $this->assertNull($row->fitid, 'no bank id, so nothing in the database refuses a second one');

        Saving::begin();
        $kept = $this->imports()->keepAfterAll($row);

        $answer = $this->answerAfterCommitting(['do' => 'keep_row', 'row' => $row->id]);

        $this->assertTheSecondWriterWasRefused('Only a row that was skipped can be imported anyway.', $answer);
        $this->assertSame([$kept->id], Transaction::query()->where('import_id', $import->id)->pluck('id')->all());
        $import->refresh();
        $this->assertSame([1, 0], [$import->added_count, $import->skipped_count]);
    }

    public function test_a_split_waits_for_a_new_amount_and_is_checked_against_it(): void
    {
        $this->needsAServer();
        $transaction = $this->typed($this->account(), '2026-03-05', '-50.00', 'Corner Grocer', $food = $this->starter("Food \u{203A} Groceries"));

        Saving::begin();
        app(TransactionService::class)->edit($transaction, ['amount' => Money::of('-60.00')]);

        $answer = $this->answerAfterCommitting(['do' => 'split', 'transaction' => $transaction->id, 'lines' => [[$food->id, '-30.00'], [null, '-20.00']]]);

        $this->assertTheSecondWriterWasRefused('The lines add up to $50.00, not the transaction\'s $60.00: short by $10.00. Change a line so they add up exactly.', $answer);
        $transaction->refresh();
        $this->assertSame([-6000, $food->id, 0], [$transaction->amount_minor, $transaction->category_id, $transaction->splits()->count()]);
    }

    public function test_a_new_amount_waits_for_a_split_and_does_not_leave_its_lines_short(): void
    {
        $this->needsAServer();
        $transaction = $this->typed($this->account(), '2026-03-05', '-50.00', 'Corner Grocer');

        Saving::begin();
        app(SplitService::class)->split($transaction, [new SplitLine(null, Money::of('-30.00')), new SplitLine(null, Money::of('-20.00'))]);

        $answer = $this->answerAfterCommitting(['do' => 'edit_amount', 'transaction' => $transaction->id, 'amount' => '-60.00']);

        $this->assertTheSecondWriterWasRefused('This transaction is split into lines. Choose where the difference goes, so the lines add up to the new amount, before saving it.', $answer);
        $transaction->refresh();
        $this->assertSame([-5000, [-3000, -2000]], [$transaction->amount_minor, $transaction->splits()->orderBy('position')->pluck('amount_minor')->all()]);
    }

    /** @return array{0: Reconciliation, 1: Transaction, 2: Transaction} a statement that matches with the first ticked, and one more on its list */
    private function readyToFinish(): array
    {
        $account = $this->account();
        $first = $this->typed($account, '2026-02-10', '100.00', 'Northwind Payroll');
        $second = $this->typed($account, '2026-02-12', '-25.00', 'Corner Grocer');
        $reconciliation = app(ReconciliationService::class)->start($account, '2026-02-28', Money::of('100.00'));
        app(ReconciliationService::class)->saveTicks($reconciliation, [$first->id]);

        return [$reconciliation, $first, $second];
    }

    public function test_a_tick_saved_while_the_statement_is_finished_is_refused(): void
    {
        $this->needsAServer();
        [$reconciliation, $first, $second] = $this->readyToFinish();

        Saving::begin();
        app(ReconciliationService::class)->finish($reconciliation);

        $answer = $this->answerAfterCommitting(['do' => 'save_ticks', 'reconciliation' => $reconciliation->id, 'ids' => [$first->id, $second->id]]);

        $this->assertTheSecondWriterWasRefused('The statement of February 28, 2026 is already reconciled. To change it, reconcile it again from the account\'s page.', $answer);
        $this->assertSame(Reconciliation::FINISHED, $reconciliation->refresh()->state);
        $this->assertSame([$first->id], Transaction::query()->where('reconciliation_id', $reconciliation->id)->whereNotNull('reconciled_on')->pluck('id')->all());
        $this->assertNull($second->refresh()->reconciliation_id);
    }

    public function test_a_statement_is_not_finished_on_ticks_that_have_just_changed(): void
    {
        $this->needsAServer();
        [$reconciliation, $first, $second] = $this->readyToFinish();

        Saving::begin();
        app(ReconciliationService::class)->saveTicks($reconciliation, [$first->id, $second->id]);

        $answer = $this->answerAfterCommitting(['do' => 'finish_reconciliation', 'reconciliation' => $reconciliation->id]);

        $this->assertStringStartsWith('The difference is ', $answer['refused'] ?? '');
        $this->assertTheSecondWriterWasRefused($answer['refused'], $answer);
        $this->assertSame(Reconciliation::OPEN, $reconciliation->refresh()->state);
        $this->assertSame(0, Transaction::query()->whereNotNull('reconciled_on')->count());
    }

    public function test_a_reconciliation_started_twice_at_once_is_started_once(): void
    {
        $this->needsAServer();
        $account = $this->account();

        Saving::begin();
        app(ReconciliationService::class)->start($account, '2026-02-28', Money::of('100.00'));

        $answer = $this->answerAfterCommitting(['do' => 'start_reconciliation', 'account' => $account->id, 'date' => '2026-02-28', 'closing' => '100.00']);

        $this->assertTheSecondWriterWasRefused('The reconciliation of Test checking\'s statement of February 28, 2026 isn\'t finished. Resume it, or start again.', $answer);
        $this->assertSame(1, Reconciliation::query()->count());
    }

    public function test_a_statement_balance_added_twice_at_once_is_added_once(): void
    {
        $this->needsAServer();
        $loan = $this->account('Test loan', AccountKind::Loan, '-1000.00');

        Saving::begin();
        app(StatementBalance::class)->add($loan, Money::of('1010.00'), '2026-02-28');

        $answer = $this->answerAfterCommitting(['do' => 'statement_balance', 'account' => $loan->id, 'owed' => '1010.00', 'date' => '2026-02-28']);

        $this->assertStringEndsWith('There is nothing to add.', $answer['refused'] ?? '');
        $this->assertTheSecondWriterWasRefused($answer['refused'], $answer);
        $this->assertSame([-1000], Transaction::query()->where('account_id', $loan->id)->pluck('amount_minor')->all());
    }

    public function test_a_category_renamed_while_another_takes_the_name_is_refused(): void
    {
        $this->needsAServer();
        $groceries = $this->starter("Food \u{203A} Groceries");
        $other = app(CategoryService::class)->add($groceries->group, 'Snacks');

        Saving::begin();
        app(CategoryService::class)->rename($other, 'Food shop');

        $answer = $this->answerAfterCommitting(['do' => 'rename_category', 'category' => $groceries->id, 'name' => 'Food shop']);

        $this->assertTheSecondWriterWasRefused('Food already has a category called Food shop.', $answer);
        $this->assertSame(['Groceries', 'Food shop'], [$groceries->refresh()->name, $other->refresh()->name]);
    }

    public function test_an_account_is_not_deleted_with_the_transaction_just_put_in_it(): void
    {
        $this->needsAServer();
        $account = $this->account();

        Saving::begin();
        $this->typed($account, '2026-03-05', '-42.50', 'Corner Grocer');

        $answer = $this->answerAfterCommitting(['do' => 'delete_account', 'account' => $account->id]);

        $this->assertStringStartsWith('Test checking holds 1 transaction, so it can\'t be deleted.', $answer['refused'] ?? '');
        $this->assertTheSecondWriterWasRefused($answer['refused'], $answer);
        $this->assertSame(1, Transaction::query()->where('account_id', $account->id)->count());
    }

    public function test_a_debt_plan_starts_after_the_payment_it_waited_for(): void
    {
        $this->needsAServer();
        $card = $this->account('Test card', AccountKind::Credit, '-900.00');
        app(Planner::class)->saveTerms($card, new Terms(22990, InterestMethod::Daily, MinimumRule::Fixed, minimumAmount: Money::of('40'), dueDay: 21));

        Saving::begin();
        $this->typed($card, '2026-03-05', '250.00', 'Payment');

        $answer = $this->answerAfterCommitting(['do' => 'keep_debt_plan', 'draft' => ['starts_on' => '2026-03-06'], 'today' => '2026-03-06']);

        $this->assertTheSecondWriterWentThrough($answer);
        $this->assertSame(65000, (int) DebtPlan::query()->sole()->debts()->sole()->start_balance_minor);
    }

    public function test_a_cushion_saved_twice_at_once_records_the_one_before_it(): void
    {
        $this->needsAServer();
        $account = $this->account();

        Saving::begin();
        app(CashFlow::class)->saveAccount($account, null, Money::of('75'), null);

        $answer = $this->answerAfterCommitting(['do' => 'cushion', 'account' => $account->id, 'cushion' => '200.00']);

        $this->assertTheSecondWriterWentThrough($answer);
        $this->assertSame(20000, (int) $account->refresh()->cushion_minor);
        $this->assertSame('75.00', HistoryEntry::query()->where('action', Action::CASH_FLOW_ACCOUNT)->orderByDesc('id')->firstOrFail()->old_values['cushion'] ?? null);
    }

    public function test_one_transaction_linked_to_two_one_time_items_at_once_pays_one(): void
    {
        $this->needsAServer();
        $account = $this->account();
        [$first, $second] = array_map(fn (string $name): PlannedItem => app(PlannedItems::class)->add(['name' => $name, 'account_id' => $account->id, 'amount' => Money::of('-120'), 'date' => '2026-03-05']), ['Car registration', 'Boat registration']);
        $paid = $this->typed($account, '2026-03-05', '-120.00', 'County clerk');

        Saving::begin();
        app(PlannedItems::class)->link($first, $paid);

        $answer = $this->answerAfterCommitting(['do' => 'link_planned', 'planned' => $second->id, 'transaction' => $paid->id]);

        $this->assertTheSecondWriterWasRefused('That transaction already pays another one-time item.', $answer);
        $this->assertSame([$paid->id, null], [$first->refresh()->transaction_id, $second->refresh()->transaction_id]);
    }

    /** The second waits one second at most, and the first is finished only once it has given up. */
    public function test_a_save_whose_wait_runs_out_is_known_and_leaves_nothing(): void
    {
        $this->needsAServer();
        $transaction = $this->typed($this->account(), '2026-03-05', '-50.00', 'Corner Grocer');

        Saving::begin();
        $answer = $this->theSecondWritersAnswer($this->startTheSecondWriter(['do' => 'edit_amount', 'transaction' => $transaction->id, 'amount' => '-60.00', 'lock_wait' => 1]));
        DB::commit();

        $this->assertSame([1205, true], [$answer['error']['database_error'] ?? null, $answer['error']['turn_missed'] ?? null], (string) json_encode($answer));
        $this->assertSame(0, $answer['transaction_level'], 'nothing left open');
        $this->assertSame(-5000, $transaction->refresh()->amount_minor);
    }
}

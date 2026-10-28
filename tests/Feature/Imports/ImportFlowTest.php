<?php

namespace Tests\Feature\Imports;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\DateFormat;
use App\Imports\ImportPreview;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Imports\RowStatus;
use App\Imports\StatementPreview;
use App\Models\Account;
use App\Models\AccountOfxId;
use App\Models\CsvMapping;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\KeepException;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The import flow: choosing accounts for an OFX file (KM11), the bank's
 * balance checked read-only (KM12), CSV columns saved and reused (KM8), and
 * everything saved together or not at all.
 */
class ImportFlowTest extends TestCase
{
    use RunsOnEngines;

    private function request(string $file, ?int $accountId = null): ImportRequest
    {
        return ImportRequest::fromFile(base_path('tests/fixtures/imports/'.$file), $accountId);
    }

    private function imports(): ImportService
    {
        return app(ImportService::class);
    }

    public function test_an_unknown_ofx_account_gets_a_suggestion_and_its_ids_are_remembered_once_chosen(): void
    {
        $card = app(AccountService::class)->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-574.91'), '2026-09-30', 'Lakeshore Bank', '7741');
        app(AccountService::class)->add('Some other card', AccountKind::Credit, Money::zero(), '2026-09-30', 'Pinecrest Card Services', '7741');
        $request = $this->request('lakeshore-sep-2026.qfx');

        $preview = $this->imports()->preview($request);
        $statement = $preview->statements[0];

        $this->assertSame(StatementPreview::UNMATCHED, $statement->match);
        $this->assertSame($card->id, $statement->suggestion->id);
        $this->assertSame('Suggested: Travel Rewards Visa is at Lakeshore Bank and also ends in 7741.', $statement->suggestionReason);
        $this->assertSame(['Choose the account for the card ending 7741, add a new account from the file, or skip it.'], $preview->problems);

        try {
            $this->imports()->commit($request);
            $this->fail('An unmatched account was imported.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('Choose the account for the card ending 7741', $e->getMessage());
        }

        $this->imports()->commit($request->with(['accounts' => [1 => $card->id]]));

        $this->assertSame($card->id, AccountOfxId::query()->sole()->account_id);
        $this->assertSame(StatementPreview::REMEMBERED, $this->imports()->preview($this->request('lakeshore-oct-2026.qfx'))->statements[0]->match);
    }

    public function test_the_ids_are_not_remembered_when_asked_not_to(): void
    {
        $card = app(AccountService::class)->add('Travel Rewards Visa', AccountKind::Credit, Money::zero(), '2026-08-01');

        $this->imports()->commit($this->request('lakeshore-sep-2026.qfx')->with(['accounts' => [1 => $card->id], 'rememberIds' => [1 => false]]));

        $this->assertSame(0, AccountOfxId::query()->count());
    }

    public function test_a_new_account_from_the_file_agrees_with_the_banks_balance(): void
    {
        $preview = $this->imports()->preview($this->request('lakeshore-oct-2026.qfx')->with(['accounts' => [1 => 'new', 2 => 'new']]));
        [$card, $savings] = $preview->statements;

        $this->assertSame(StatementPreview::NEW, $card->match);
        $this->assertFalse($card->account->exists);
        $this->assertSame(['Lakeshore Bank Credit card 7741', AccountKind::Credit, '2026-09-24'], [$card->account->name, $card->account->kind, $card->account->opening_date->format('Y-m-d')]);
        $this->assertSame(18, $card->count(RowStatus::ADDED));
        $this->assertTrue($card->ledger->agrees);
        $this->assertSame(['Lakeshore Bank Savings 1186', AccountKind::Savings], [$savings->account->name, $savings->account->kind]);

        $this->imports()->commit($this->request('lakeshore-oct-2026.qfx')->with(['accounts' => [1 => 'new', 2 => 'new'], 'newAccounts' => [1 => ['name' => 'Travel Rewards Visa']]]));

        $visa = Account::query()->where('name', 'Travel Rewards Visa')->sole();
        $this->assertSame("\u{2212}\$1,284.57", app(Balances::class)->on($visa, '2026-10-23')->format());
        $this->assertSame('$8,005.12', app(Balances::class)->current(Account::query()->where('last_four', '1186')->sole())->format());
        $this->assertSame(2, AccountOfxId::query()->count());
    }

    public function test_the_banks_balance_is_compared_and_a_difference_is_shown_not_fixed(): void
    {
        // An opening balance $10.00 off from the bank's.
        $card = app(AccountService::class)->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-564.91'), '2026-09-30');

        $ledger = $this->imports()->preview($this->request('lakeshore-oct-2026.qfx')->with(['accounts' => [1 => $card->id, 2 => 'skip']]))->statements[0]->ledger;

        $this->assertFalse($ledger->agrees);
        $this->assertSame("The bank says \u{2212}\$1,284.57 on Oct 23, 2026. After this import, Keep's balance on that day is \u{2212}\$1,274.57, \$10.00 apart. Nothing is changed to make them agree: look for a transaction missing from Keep, or one in it twice.", $ledger->message);
    }

    public function test_a_balance_from_before_the_opening_date_cannot_be_compared(): void
    {
        $card = app(AccountService::class)->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-574.91'), '2026-09-30');

        $ledger = $this->imports()->preview($this->request('lakeshore-sep-2026.qfx')->with(['accounts' => [1 => $card->id]]))->statements[0]->ledger;

        $this->assertNull($ledger->agrees);
        $this->assertStringContainsString("Keep has no balance for Travel Rewards Visa before its opening date (Sep 30, 2026), so the two can't be compared.", $ledger->message);
    }

    public function test_skipped_and_failed_statements_import_nothing_and_say_why(): void
    {
        $savings = app(AccountService::class)->add('Northfield savings', AccountKind::Savings, Money::of('1000'), '2026-09-30');
        $preview = $this->imports()->preview($this->request('mixed-currency-and-failed.ofx')->with(['accounts' => [2 => $savings->id]]));

        $this->assertSame(StatementPreview::SKIPPED, $preview->statements[0]->match);
        $this->assertStringContainsString('in CAD', (string) $preview->statements[0]->error);
        $this->assertSame(RowStatus::ACCOUNT_SKIPPED, $preview->statements[0]->rows[0]->status);
        $this->assertTrue($preview->canImport());

        $import = $this->imports()->commit($this->request('mixed-currency-and-failed.ofx')->with(['accounts' => [2 => $savings->id]]));
        $this->assertSame([2, 1, 1], [$import->row_count, $import->added_count, $import->account_skipped_count]);
        $this->assertTrue($preview->statements[1]->ledger->agrees);
    }

    public function test_a_refused_file_is_a_problem_in_the_review(): void
    {
        $preview = $this->imports()->preview($this->request('refused-sign-in-page.ofx'));

        $this->assertFalse($preview->canImport());
        $this->assertStringContainsString('This file is a web page', $preview->problems[0]);
    }

    public function test_csv_columns_are_saved_and_reused_and_the_step_returns_when_they_change(): void
    {
        $this->travelTo('2026-10-03 20:00:00');
        $checking = app(AccountService::class)->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');

        // No saved columns: the column step is needed.
        $september = $this->imports()->preview($this->request('northfield-checking-sep-2026.csv', $checking->id));
        $this->assertSame(ImportPreview::COLUMNS_NEW, $september->columnsStatus);
        $this->assertTrue($september->needsColumnStep());

        $this->travelTo('2026-10-03 20:15:00');
        $this->imports()->commit($this->request('northfield-checking-sep-2026.csv', $checking->id));
        $saved = CsvMapping::query()->sole();
        $this->assertSame('Transaction Date', json_decode($saved->mapping, true)['date']);
        $this->assertSame(Action::CSV_COLUMNS_SAVED, History::of('account', $checking->id)->first()->action);

        // The same columns: straight to the review (KM8).
        $again = $this->imports()->preview($this->request('northfield-checking-sep-2026.csv', $checking->id));
        $this->assertSame(ImportPreview::COLUMNS_SAVED, $again->columnsStatus);
        $this->assertFalse($again->needsColumnStep());
        $this->assertSame('Read with the columns saved for Everyday Checking on Oct 3, 2026.', $again->columnsNote);

        // A column more: the step returns, saying which.
        $october = $this->imports()->preview($this->request('northfield-checking-oct-2026.csv', $checking->id));
        $this->assertSame(ImportPreview::COLUMNS_CHANGED, $october->columnsStatus);
        $this->assertSame("This file has a column, Check Number, that the file you saved columns from on October 3, 2026 didn't have, so the columns saved for Everyday Checking don't fit it. Keep has guessed from the column names: check each one against the preview.", $october->columnsNote);
    }

    public function test_columns_chosen_on_the_step_are_used_and_saved_only_when_asked(): void
    {
        $checking = app(AccountService::class)->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');
        $request = $this->request('northfield-checking-oct-2026.csv', $checking->id);
        $guess = $this->imports()->preview($request)->columns;

        // Choosing Posted Date and DD/MM/YYYY instead changes what is read.
        $chosen = new CsvColumns($guess->names, true, 'Posted Date', DateFormat::DayMonthYear, 'Description', 'Memo', CsvColumns::TWO, null, 'Debit', 'Credit');
        $preview = $this->imports()->preview($request->with(['columns' => $chosen]));

        $this->assertSame(ImportPreview::COLUMNS_CHOSEN, $preview->columnsStatus);
        $this->assertSame('You chose DD/MM/YYYY.', $preview->dateReason);
        $this->assertGreaterThan(2, $preview->statements[0]->count(RowStatus::UNREADABLE));

        $this->imports()->commit($request->with(['rememberColumns' => false]));
        $this->assertSame(0, CsvMapping::query()->count());
    }

    public function test_a_csv_file_needs_an_account(): void
    {
        $preview = $this->imports()->preview($this->request('northfield-checking-oct-2026.csv'));

        $this->assertSame(['A CSV file does not say which account it is for. Choose the account.'], $preview->problems);
    }

    public function test_an_import_is_saved_whole_with_every_rows_outcome_and_history(): void
    {
        $checking = app(AccountService::class)->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');
        $import = $this->imports()->commit($this->request('northfield-checking-oct-2026.csv', $checking->id));

        $this->assertSame(['csv', $checking->id, 47], [$import->format, $import->account_id, $import->row_count]);
        $this->assertSame(hash_file('sha256', base_path('tests/fixtures/imports/northfield-checking-oct-2026.csv')), $import->file_hash);
        $this->assertSame('Transaction Date', $import->mapping()['date']);

        // The counts agree with the rows.
        $tally = ImportRow::query()->where('import_id', $import->id)->get()->countBy('status')->all();
        $this->assertSame(['added' => 45, 'unreadable' => 2], $tally);
        $this->assertSame($import->added_count, Transaction::query()->where('import_id', $import->id)->count());

        $unreadable = ImportRow::query()->where('import_id', $import->id)->where('line', 24)->sole();
        $this->assertSame('The date 10/32/2026 is not a real date.', $unreadable->reason);
        $this->assertSame('10/32/2026', json_decode($unreadable->raw, true)['Transaction Date']);

        $paycheck = Transaction::query()->where('import_id', $import->id)->where('import_line', 2)->sole();
        // The payee is the bank's text tidied; the bank's text is kept (Keep 0.2, plan decision V5).
        $this->assertSame(['Brightline Logistics Payroll', 'BRIGHTLINE LOGISTICS PAYROLL PPD', 'Direct deposit', Transaction::IMPORTED, Transaction::BY_TIDY], [$paycheck->payee, $paycheck->bank_text, $paycheck->memo, $paycheck->source, $paycheck->payeeSetBy()]);
        $this->assertSame(Action::TRANSACTION_IMPORTED, History::of('transaction', $paycheck->id)->sole()->action);
        $this->assertSame(Action::IMPORT_COMMITTED, History::of('import', $import->id)->sole()->action);
    }

    public function test_nothing_is_saved_when_an_import_fails_part_way(): void
    {
        $checking = app(AccountService::class)->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');
        $request = $this->request('lakeshore-oct-2026.qfx')->with(['accounts' => [1 => $checking->id, 2 => 'new'], 'newAccounts' => [2 => ['name' => 'Everyday Checking']]]);

        try {
            $this->imports()->commit($request);
            $this->fail('The import went through with a name already taken.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('You already have an account called Everyday Checking.', $e->getMessage());
        }

        $this->assertSame(0, Import::query()->count());
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(1, Account::query()->count());
    }
}

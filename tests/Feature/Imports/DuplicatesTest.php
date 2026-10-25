<?php

namespace Tests\Feature\Imports;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Imports\RowStatus;
use App\Models\Account;
use App\Models\ImportRow;
use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Money\Money;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Duplicates (mockup questions KM9, KM10 and KM15): never dropped silently,
 * "Skip it" chosen for a possible duplicate, exact OFX repeats skipped and
 * counted, and deleted rows remembered.
 */
class DuplicatesTest extends TestCase
{
    use RunsOnEngines;

    private function account(string $name, AccountKind $kind = AccountKind::Checking, string $opening = '0', string $on = '2026-09-30', ?string $lastFour = null): Account
    {
        return app(AccountService::class)->add($name, $kind, Money::of($opening), $on, null, $lastFour);
    }

    private function request(string $file, ?Account $account = null): ImportRequest
    {
        return ImportRequest::fromFile(base_path('tests/fixtures/imports/'.$file), $account?->id);
    }

    private function imports(): ImportService
    {
        return app(ImportService::class);
    }

    public function test_an_ofx_file_imported_twice_is_already_in_keep_the_second_time(): void
    {
        $checking = $this->account('Old Mill checking', lastFour: '0375');
        $request = $this->request('old-mill-checking-2.2.ofx', $checking);

        $first = $this->imports()->commit($request);
        $this->assertSame(6, $first->added_count);

        $again = $this->imports()->preview($request);
        $statement = $again->statements[0];

        $this->assertStringContainsString('You imported this same file on', $again->notes[0]);
        // Five have a bank id already in Keep: the same transactions, skipped and counted (KM10).
        $this->assertSame(5, $statement->count(RowStatus::ALREADY));
        // The one without a bank id is compared by date, amount and description.
        $this->assertSame([4], array_map(fn ($r) => $r->line(), $statement->rowsWith(RowStatus::DUPLICATE_SKIPPED)));
        $this->assertSame(0, $statement->count(RowStatus::ADDED));

        $second = $this->imports()->commit($request);
        $this->assertSame([0, 5, 1], [$second->added_count, $second->already_count, $second->skipped_count]);
        $this->assertSame(6, Transaction::query()->count());
    }

    public function test_a_csv_file_imported_twice_offers_every_row_as_a_possible_duplicate(): void
    {
        $card = $this->account('Everyday Cash Mastercard', AccountKind::Credit, '-251.76');
        $request = $this->request('pinecrest-activity-2026-10-23.csv', $card);
        $this->imports()->commit($request);

        $preview = $this->imports()->preview($request);

        $this->assertSame(5, $preview->statements[0]->count(RowStatus::DUPLICATE_SKIPPED));
        $this->assertTrue($preview->statements[0]->change()->isZero());
    }

    public function test_a_renamed_payee_does_not_hide_a_duplicate(): void
    {
        $card = $this->account('Everyday Cash Mastercard', AccountKind::Credit, '-251.76');
        $request = $this->request('pinecrest-activity-2026-10-23.csv', $card);
        $this->imports()->commit($request);

        $panera = Transaction::query()->where('bank_text', 'PANERA BREAD #204512')->sole();
        app(TransactionService::class)->edit($panera, ['payee' => 'Panera Bread']);

        $row = collect($this->imports()->preview($request)->statements[0]->rows)->first(fn ($r) => $r->row->bankText === 'PANERA BREAD #204512');

        $this->assertSame(RowStatus::DUPLICATE_SKIPPED, $row->status);
        $this->assertSame('Panera Bread', $row->duplicate->payee);
        $this->assertStringContainsString('The same date, amount and description as Panera Bread, already in Everyday Cash Mastercard, imported', $row->reason);
    }

    public function test_a_possible_duplicate_can_be_kept_at_the_import_or_after_all(): void
    {
        $card = $this->account('Everyday Cash Mastercard', AccountKind::Credit, '-251.76');
        $request = $this->request('pinecrest-activity-2026-10-23.csv', $card);
        $this->imports()->commit($request);

        // Kept at the import: row 3.
        $import = $this->imports()->commit($request->with(['keep' => [3]]));
        $this->assertSame([1, 5, 4], [$import->added_count, $import->duplicate_count, $import->skipped_count]);

        // Kept after all, later: row 4 (KM9).
        $row = ImportRow::query()->where('import_id', $import->id)->where('line', 4)->sole();
        $transaction = $this->imports()->keepAfterAll($row);

        $this->assertSame(RowStatus::DUPLICATE_KEPT, $row->refresh()->status);
        $this->assertSame($transaction->id, $row->transaction_id);
        $this->assertSame($import->id, $transaction->import_id);
        $this->assertSame([2, 3], [$import->refresh()->added_count, $import->skipped_count]);
        $this->assertSame(7, Transaction::query()->where('account_id', $card->id)->count());
    }

    public function test_a_deleted_csv_row_comes_back_as_a_possible_duplicate_deleted_before(): void
    {
        $card = $this->account('Everyday Cash Mastercard', AccountKind::Credit, '-251.76');
        $request = $this->request('pinecrest-activity-2026-10-23.csv', $card);
        $this->imports()->commit($request);
        app(TransactionService::class)->delete(Transaction::query()->where('bank_text', 'LYFT *RIDE TUE 8AM')->sole());

        // A second file with the same rows: the deleted one is offered, not brought back silently (KM15).
        $row = collect($this->imports()->preview($request)->statements[0]->rows)->first(fn ($r) => $r->row->bankText === 'LYFT *RIDE TUE 8AM');

        $this->assertSame(RowStatus::DUPLICATE_SKIPPED, $row->status);
        $this->assertSame('deletion', $row->duplicateOf);
        $this->assertStringStartsWith('Deleted before:', $row->reason);

        // Keeping it brings it back and forgets the deletion.
        $this->imports()->commit($request->with(['keep' => [$row->line()]]));
        $this->assertSame(1, Transaction::query()->where('bank_text', 'LYFT *RIDE TUE 8AM')->count());
        $this->assertSame(0, RememberedDeletion::query()->count());
    }

    public function test_a_deleted_ofx_row_is_remembered_by_its_bank_id(): void
    {
        $checking = $this->account('Old Mill checking');
        $request = $this->request('old-mill-checking-2.2.ofx', $checking);
        $this->imports()->commit($request);
        app(TransactionService::class)->delete(Transaction::query()->where('fitid', 'OM20261003B7')->sole());

        $row = collect($this->imports()->preview($request)->statements[0]->rows)->first(fn ($r) => $r->row->fitid === 'OM20261003B7');

        $this->assertSame(RowStatus::DUPLICATE_SKIPPED, $row->status);
        $this->assertSame('deletion', $row->duplicateOf);
        $this->assertStringContainsString('the same bank id', $row->reason);
    }

    public function test_repeated_bank_ids_within_a_file(): void
    {
        $hsa = $this->account('Health savings (HSA)', AccountKind::Other, '3412.88');
        $preview = $this->imports()->preview($this->request('summit-hsa-quirks.ofx', $hsa));
        $rows = collect($preview->statements[0]->rows)->keyBy(fn ($r) => $r->line());

        // An exact repeat is a possible duplicate of the earlier row.
        $this->assertSame(RowStatus::DUPLICATE_SKIPPED, $rows[6]->status);
        $this->assertSame(['row', 5], [$rows[6]->duplicateOf, $rows[6]->duplicateLine]);
        // A different transaction under a reused id is new, with a numbered id.
        $this->assertSame([RowStatus::ADDED, 'S1006#2'], [$rows[8]->status, $rows[8]->row->fitid]);

        $this->assertEquals(['added' => 9, 'duplicate_skipped' => 1, 'unreadable' => 4], collect($preview->statements[0]->rows)->countBy(fn ($r) => $r->status)->sortKeys()->all());

        // Keeping the repeat gives it an id of its own.
        $this->imports()->commit($this->request('summit-hsa-quirks.ofx', $hsa)->with(['keep' => [6]]));
        $this->assertEqualsCanonicalizing(['S1005', 'S1005#2'], Transaction::query()->where('bank_text', 'VISION CENTER COPAY')->pluck('fitid')->all());
    }

    public function test_an_ofx_row_matching_a_csv_imported_transaction_is_a_possible_duplicate(): void
    {
        // The same account came in from a CSV file first, which has no bank ids.
        $checking = $this->account('Everyday Checking');
        Transaction::query()->create([
            'account_id' => $checking->id, 'date' => '2026-10-03', 'amount_minor' => -4217,
            'payee' => 'Corner Market', 'bank_text' => 'CORNER MARKET <DOWNTOWN>', 'source' => Transaction::IMPORTED,
        ]);

        $preview = $this->imports()->preview($this->request('old-mill-checking-2.2.ofx', $checking));

        $this->assertSame([2], array_map(fn ($r) => $r->line(), $preview->statements[0]->rowsWith(RowStatus::DUPLICATE_SKIPPED)));
    }

    public function test_the_banks_record_of_a_transfer_keep_added_is_a_possible_duplicate(): void
    {
        $checking = $this->account('Everyday Checking', opening: '1000');
        $savings = $this->account('Joint Savings', AccountKind::Savings, '12250');
        $payment = Transaction::query()->create([
            'account_id' => $checking->id, 'date' => '2026-10-20', 'amount_minor' => -20000,
            'payee' => 'TRANSFER TO SAV 9032', 'bank_text' => 'TRANSFER TO SAV 9032', 'source' => Transaction::IMPORTED,
        ]);
        app(TransferService::class)->markWithNewSide($payment, $savings);

        // Now the savings account's own file arrives, with the same transfer seen from its side.
        $file = "Date,Description,Amount\n10/21/2026,TRANSFER FROM CHK 4417,200.00\n10/22/2026,DIVIDEND,1.10\n";
        $preview = $this->imports()->preview(new ImportRequest('savings.csv', $file, $savings->id));
        $rows = $preview->statements[0]->rows;

        $this->assertSame(RowStatus::DUPLICATE_SKIPPED, $rows[0]->status);
        $this->assertStringContainsString('the other side of a transfer that Keep added', $rows[0]->reason);
        $this->assertSame(RowStatus::ADDED, $rows[1]->status);
    }

    public function test_two_identical_rows_are_two_transactions(): void
    {
        $checking = $this->account('Everyday Checking');
        $file = "Date,Description,Amount\n10/03/2026,COFFEE CART,-3.50\n10/03/2026,COFFEE CART,-3.50\n";
        $request = new ImportRequest('coffee.csv', $file, $checking->id);

        $this->assertSame(2, $this->imports()->preview($request)->statements[0]->count(RowStatus::ADDED));
        $this->imports()->commit($request);

        // Each existing coffee is matched by one row at most.
        $this->assertSame(2, $this->imports()->preview($request)->statements[0]->count(RowStatus::DUPLICATE_SKIPPED));
        $more = "Date,Description,Amount\n10/03/2026,COFFEE CART,-3.50\n10/03/2026,COFFEE CART,-3.50\n10/03/2026,COFFEE CART,-3.50\n";
        $this->assertSame(1, $this->imports()->preview(new ImportRequest('coffee.csv', $more, $checking->id))->statements[0]->count(RowStatus::ADDED));
    }

    public function test_rows_on_or_before_the_opening_date_are_listed_not_imported(): void
    {
        $checking = $this->account('Everyday Checking', opening: '3046.32');
        $preview = $this->imports()->preview($this->request('northfield-checking-sep-2026.csv', $checking));
        $statement = $preview->statements[0];

        $this->assertSame([2, 3, 4, 5, 6], array_map(fn ($r) => $r->line(), $statement->rowsWith(RowStatus::BEFORE_OPENING)));
        $this->assertSame("On or before Everyday Checking's opening date (Sep 30, 2026), so its opening balance already includes it.", $statement->rowsWith(RowStatus::BEFORE_OPENING)[0]->reason);
        $this->assertSame(3, $statement->count(RowStatus::ADDED));
    }
}

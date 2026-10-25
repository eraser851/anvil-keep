<?php

namespace Tests\Feature\Imports;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Imports\RowStatus;
use App\Models\Category;
use App\Models\ImportRow;
use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * An import undone as a whole, at any time, with counts of what changed
 * since (mockup question KM13).
 */
class UndoTest extends TestCase
{
    use RunsOnEngines;

    public function test_an_import_then_edits_then_the_undo(): void
    {
        app(CategoryService::class)->installStarterSet();
        $accounts = app(AccountService::class);
        $checking = $accounts->add('Everyday Checking', AccountKind::Checking, Money::of('3046.32'), '2026-09-30');
        $savings = $accounts->add('Joint Savings', AccountKind::Savings, Money::of('12250'), '2026-09-30');
        $card = $accounts->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-574.91'), '2026-09-30');
        $imports = app(ImportService::class);

        $cardFile = ImportRequest::fromFile(base_path('tests/fixtures/imports/lakeshore-oct-2026.qfx'));
        $imports->commit($cardFile->with(['accounts' => [1 => $card->id, 2 => 'skip']]));

        $request = ImportRequest::fromFile(base_path('tests/fixtures/imports/northfield-checking-oct-2026.csv'), $checking->id);
        $import = $imports->commit($request);
        $this->assertSame(45, $import->added_count);
        $this->assertSame('$4,338.36', app(Balances::class)->current($checking)->format());

        // A typed transaction, which the undo must not touch.
        $typed = app(TransactionService::class)->add($checking, '2026-10-19', Money::of('-120'), 'Riverside Piano Studio');

        // Edits since the import: a category, a rename, a deletion, and two transfers.
        $fuel = Category::query()->where('name', 'Fuel')->firstOrFail();
        $shell = Transaction::query()->where('import_id', $import->id)->where('bank_text', 'SHELL OIL 57442 OAKLAND CA')->orderBy('date')->first();
        app(TransactionService::class)->edit($shell, ['category_id' => $fuel->id, 'payee' => 'Shell']);
        app(TransactionService::class)->delete(Transaction::query()->where('import_id', $import->id)->where('bank_text', 'NETFLIX.COM LOS GATOS CA')->sole());

        $toSavings = Transaction::query()->where('import_id', $import->id)->where('bank_text', 'NORTHFIELD ONLINE TRANSFER TO SAV 9032')->sole();
        app(TransferService::class)->markWithNewSide($toSavings, $savings);
        $toCard = Transaction::query()->where('import_id', $import->id)->where('bank_text', 'LAKESHORE BANK CC PAYMENT ONLINE PMT')->sole();
        app(TransferService::class)->link($toCard, app(TransferService::class)->candidates($toCard, $card)->first());

        $summary = $imports->undoPreview($import);
        $this->assertSame(44, $summary->transactionCount);
        $this->assertSame(1, $summary->categorized);
        $this->assertSame(1, $summary->renamed);
        $this->assertSame(2, $summary->transfers);
        $this->assertSame(1, $summary->deletedSince);
        $this->assertSame(['Joint Savings'], array_map(fn (Transaction $t) => $t->account->name, $summary->otherSidesRemoved));
        $this->assertSame(['Travel Rewards Visa'], array_map(fn (Transaction $t) => $t->account->name, $summary->otherSidesUnlinked));
        $this->assertSame(['$4,233.85', '$2,926.32'], [$summary->balanceOf($checking)['before']->format(), $summary->balanceOf($checking)['after']->format()]);
        $this->assertSame(['$12,650.00', '$12,250.00'], [$summary->balanceOf($savings)['before']->format(), $summary->balanceOf($savings)['after']->format()]);
        $this->assertNull($summary->balanceOf($card));

        $imports->undo($import);

        $this->assertSame('$2,926.32', app(Balances::class)->current($checking)->format());
        $this->assertSame('$12,250.00', app(Balances::class)->current($savings)->format());
        $this->assertSame(0, Transaction::query()->where('import_id', $import->id)->count());
        $this->assertNotNull($typed->fresh());
        $this->assertFalse(Transaction::query()->where('bank_text', 'PAYMENT THANK YOU')->sole()->isTransfer());

        // The rows keep their outcome; their transactions are gone.
        $this->assertSame(0, ImportRow::query()->where('import_id', $import->id)->whereNotNull('transaction_id')->count());
        $this->assertSame(45, ImportRow::query()->where('import_id', $import->id)->where('status', RowStatus::ADDED)->count());

        $entry = History::of('import', $import->id)->first();
        $this->assertSame(Action::IMPORT_UNDONE, $entry->action);
        $this->assertSame(44, $entry->new_values['removed']);
        $this->assertCount(45, $entry->old_values['transactions']);

        // Undone once only; nothing in it can be kept after all now.
        try {
            $imports->undo($import);
            $this->fail('An import was undone twice.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('already undone', $e->getMessage());
        }

        // The undo is not a deletion: importing the file again brings the rows back as new,
        // except the one deleted by hand, which is offered as deleted before.
        $again = $imports->preview($request);
        $this->assertSame(44, $again->statements[0]->count(RowStatus::ADDED));
        $this->assertSame(1, $again->statements[0]->count(RowStatus::DUPLICATE_SKIPPED));
        $this->assertSame(1, RememberedDeletion::query()->count());
    }

    public function test_a_skipped_row_of_an_undone_import_cannot_be_kept(): void
    {
        $card = app(AccountService::class)->add('Everyday Cash Mastercard', AccountKind::Credit, Money::of('-251.76'), '2026-09-30');
        $request = ImportRequest::fromFile(base_path('tests/fixtures/imports/pinecrest-activity-2026-10-23.csv'), $card->id);
        $imports = app(ImportService::class);
        $imports->commit($request);
        $second = $imports->commit($request);
        $imports->undo($second);

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage('This import was undone');

        $imports->keepAfterAll(ImportRow::query()->where('import_id', $second->id)->firstOrFail());
    }

    public function test_an_ofx_import_into_two_accounts_is_undone_in_both(): void
    {
        $accounts = app(AccountService::class);
        $card = $accounts->add('Travel Rewards Visa', AccountKind::Credit, Money::of('-574.91'), '2026-09-30', 'Lakeshore Bank', '7741');
        $savings = $accounts->add('Emergency Fund', AccountKind::Savings, Money::of('7994.08'), '2026-09-30', 'Lakeshore Bank', '1186');
        $imports = app(ImportService::class);
        $import = $imports->commit(ImportRequest::fromFile(base_path('tests/fixtures/imports/lakeshore-oct-2026.qfx'))->with(['accounts' => [1 => $card->id, 2 => $savings->id]]));

        $this->assertSame("\u{2212}\$1,284.57", app(Balances::class)->current($card)->format());
        $this->assertSame('$8,005.12', app(Balances::class)->current($savings)->format());

        $imports->undo($import);

        $this->assertSame("\u{2212}\$574.91", app(Balances::class)->current($card)->format());
        $this->assertSame('$7,994.08', app(Balances::class)->current($savings)->format());
    }
}

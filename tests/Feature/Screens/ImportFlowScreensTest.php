<?php

namespace Tests\Feature\Screens;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\Imports\Csv\CsvColumns;
use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Imports\PendingImports;
use App\Imports\RowStatus;
use App\Models\Account;
use App\Models\AccountOfxId;
use App\Models\HouseholdPerson;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Money;
use App\People\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * The whole import flow on the screens (plan item 7, K6; mockup screens 13 to
 * 19): choose a file; match an OFX or QFX file's accounts (KM11, KM12) or a
 * CSV file's columns, with a preview, remembered per account (KM7, KM8);
 * review, with possible duplicates shown for review and never dropped
 * silently (KM9, KM10); the result, with "Import anyway"; and undo of the
 * whole import (KM13).
 */
class ImportFlowScreensTest extends TestCase
{
    use BuildsTheHousehold;
    use RunsOnEngines;

    /** @var array<string, Account> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => 'not-a-real-password-1']));
        $this->at('2026-10-24 09:00');
        app(CategoryService::class)->installStarterSet();

        // The household's accounts, opened at their balances at the end of September 30.
        foreach ($this->household()['accounts'] as $row) {
            $this->made[$row['key']] = app(AccountService::class)->add($row['name'], AccountKind::from($row['kind']), Money::ofMinor($row['sep30']), '2026-09-30', $row['institution'], $row['last_four']);
        }
    }

    public function test_choosing_a_file_page(): void
    {
        $this->get(route('imports.create', ['account' => $this->made['chk']->id]))->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('Let the file say (OFX, QFX)')
            ->assertSee('<option value="'.$this->made['chk']->id.'" selected>Everyday Checking</option>', false)
            ->assertSee('Which file to download');
    }

    public function test_a_csv_file_the_first_time_its_columns_then_the_review_then_the_result(): void
    {
        $chk = $this->made['chk'];

        // 1. Choose the file: a CSV file with no saved columns goes to the column step.
        $token = $this->upload('northfield-checking-sep-2026.csv', $chk->id, 'columns');

        $this->get(route('imports.pending.columns', $token))->assertOk()
            ->assertSee('The first file for Everyday Checking')
            ->assertSee('What each column holds')
            ->assertSee('<option value="Transaction Date" selected>Transaction Date</option>', false)
            ->assertSee('The first rows of your file')
            ->assertSee('SAFEWAY #1711 OAKLAND CA')
            ->assertSee('How Keep reads them')
            ->assertSee('September 24, 2026')
            ->assertSee("\u{2212}\$54.21")
            ->assertSee('Remember these columns for Everyday Checking');

        // 2. Accept Keep's guess, remembered for the account.
        $this->post(route('imports.pending.columns.store', $token), $this->guessedColumns('northfield-checking-sep-2026.csv', $chk) + ['remember' => '1', 'then' => 'review'])
            ->assertRedirect(route('imports.pending.review', $token));

        // 3. The review: what is new, and the rows before the opening date, which the opening balance holds.
        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('Review before importing')
            ->assertSee('Rows Keep already has')
            ->assertSee('on or before Everyday Checking\'s opening date (September 30, 2026)', false)
            ->assertSee('Together they change Everyday Checking\'s balance by <strong class="amount">+$1,247.79</strong>, from $3,046.32 to <strong class="amount">$4,294.11</strong>.', false)
            ->assertSee('Import 3 transactions');
        $this->assertSame(0, Transaction::query()->count());

        // 4. Import, and the result.
        $import = $this->commit($token);
        $this->assertSame(3, $import->added_count);
        $this->get(route('imports.show', $import))->assertOk()
            ->assertSee('Import finished')
            ->assertSee('Imported 3 transactions into Everyday Checking.')
            ->assertSee('Give them categories')
            ->assertSee('Undo this import');

        $this->assertNotNull($chk->refresh()->csvMapping);
        $this->assertFalse(is_dir($this->dataDirectory().DIRECTORY_SEPARATOR.PendingImports::FOLDER) && glob($this->dataDirectory().DIRECTORY_SEPARATOR.PendingImports::FOLDER.DIRECTORY_SEPARATOR.'*') !== []);
    }

    public function test_the_october_csv_its_changed_columns_its_duplicates_kept_or_skipped_and_undo(): void
    {
        $chk = $this->made['chk'];
        $this->importDirectly('northfield-checking-sep-2026.csv', $chk);

        // The file gained a column, so the column step appears again with the reason (KM8).
        $this->at('2026-10-24 09:41');
        $token = $this->upload('northfield-checking-oct-2026.csv', $chk->id, 'columns');
        $this->get(route('imports.pending.columns', $token))->assertOk()
            ->assertSee('The columns have changed')
            ->assertSee('This file has a column, Check Number, that the file you saved columns from on October 24, 2026 didn\'t have')
            ->assertSee('Found in the file: 46 of the 47 dates fit MM/DD/YYYY, and 10/23/2026 can only be read that way.')
            ->assertSee('Not used: Posted Date, Balance and Check Number.');

        $this->post(route('imports.pending.columns.store', $token), $this->guessedColumns('northfield-checking-oct-2026.csv', $chk) + ['remember' => '1', 'then' => 'review']);

        // The review: 42 new, 3 possible duplicates beside what they match, 2 rows not read.
        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSeeInOrder(['New', '42', 'Possible duplicates', '3', 'Couldn\'t be read', '2', 'Rows in the file', '47'], false)
            ->assertSeeInOrder([
                'Possible duplicates (3)',
                'In this file, row 2', 'BRIGHTLINE LOGISTICS PAYROLL PPD', 'October 1, 2026 · +$3,184.22',
                'Already in Everyday Checking', 'Brightline Logistics Payroll', 'imported Oct 24, 2026 from northfield-checking-sep-2026.csv',
                'name="duplicate[2]" value="skip" checked',
                'In this file, row 3', 'In this file, row 4',
            ], false)
            ->assertSeeInOrder(['Rows that couldn\'t be read (2)', 'Row 24', 'The date 10/32/2026 is not a real date.', 'Row 38', 'Neither Debit nor Credit has an amount.'], false)
            ->assertSee('New transactions (42)')
            ->assertSee('Show the other 32')
            ->assertSee('from $4,294.11 to <strong class="amount">$4,338.36</strong>.', false)
            ->assertSee('Import 42 transactions');

        // Keep row 4 after all; the two others are skipped, not dropped.
        $import = $this->commit($token, ['duplicate' => [2 => 'skip', 3 => 'skip', 4 => 'keep']]);
        $this->assertSame([43, 3, 2, 2], [$import->added_count, $import->duplicate_count, $import->skipped_count, $import->unreadable_count]);
        $this->assertSame('$4,251.93', app(Balances::class)->current($chk)->format());

        $result = $this->get(route('imports.show', $import))->assertOk()
            ->assertSee('Imported 43 transactions into Everyday Checking; 2 possible duplicates skipped.')
            ->assertSee('2 rows couldn&#039;t be read and were not imported.', false)
            ->assertSeeInOrder(['Possible duplicates (3)', 'BRIGHTLINE LOGISTICS PAYROLL PPD', 'Import anyway', 'MAPLE COURT APTS WEB PMT', 'Import anyway', 'TRADER JOE S #552 OAKLAND CA', 'Kept'])
            ->assertSee('Rows 24 and 38')
            ->assertSee('Row 24:</strong> The date 10/32/2026 is not a real date.', false);

        // "Import anyway" (KM9; Keep 0.3, W2).
        $row = ImportRow::query()->where('import_id', $import->id)->where('line', 2)->sole();
        $this->post(route('imports.rows.keep', [$import, $row]))->assertRedirect(route('imports.show', $import));
        $this->assertSame(RowStatus::DUPLICATE_KEPT, $row->refresh()->status);
        $this->assertSame(44, $import->refresh()->added_count);

        // Undo, with the balance before and after (KM13).
        $this->get(route('imports.undo', $import))->assertOk()
            ->assertSee('Undo this import?')
            ->assertSee('Everyday Checking\'s balance goes from <strong class="amount">$7,436.15</strong> to <strong class="amount">$4,294.11</strong>.', false)
            ->assertSee('Transactions you typed in yourself are not touched.');

        $this->post(route('imports.undo.store', $import))->assertRedirect(route('imports.index'));
        $this->assertTrue($import->refresh()->isUndone());
        $this->assertSame('$4,294.11', app(Balances::class)->current($chk)->format());

        $this->get(route('imports.index'))->assertOk()
            ->assertSee('Undid the import of northfield-checking-oct-2026.csv: removed 44 transactions.')
            ->assertSee('Undone Oct 24, 2026');
        $this->get(route('imports.show', $import))->assertSee('This import was undone on')->assertDontSee('Import anyway');
    }

    public function test_saved_columns_that_fit_go_straight_to_the_review(): void
    {
        $chk = $this->made['chk'];
        $this->importDirectly('northfield-checking-sep-2026.csv', $chk);

        $token = $this->upload('northfield-checking-sep-2026.csv', $chk->id, 'review');

        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('You imported this same file on Oct 24, 2026.')
            ->assertSee('Possible duplicates (3)')
            ->assertSee('Import 0 transactions');
    }

    public function test_a_qfx_file_its_accounts_matched_suggested_and_remembered(): void
    {
        $visa = $this->made['visa'];
        $emg = $this->made['emg'];

        // Neither account has bank ids yet: both are suggested by bank and last four (KM11).
        $token = $this->upload('lakeshore-oct-2026.qfx', null, 'accounts');

        $this->get(route('imports.pending.accounts', $token))->assertOk()
            ->assertSee('Match the accounts')
            ->assertSee('QFX (OFX 1.02)')
            ->assertSeeInOrder(['Credit card ending 7741', 'Choose the account for this one', 'Not matched yet', 'institution 5571, account ending 7741', 'Suggested: Travel Rewards Visa is at Lakeshore Bank and also ends in 7741.'])
            ->assertSeeInOrder(['Savings ending 1186', 'Suggested: Emergency Fund is at Lakeshore Bank and also ends in 1186.'])
            ->assertSee('<option value="'.$visa->id.'" selected>Travel Rewards Visa</option>', false)
            ->assertSee('Remember these ids for the account chosen');

        // Going on without a choice is refused, with what to do.
        $this->post(route('imports.pending.accounts.store', $token), ['account' => [1 => '', 2 => '']])
            ->assertRedirect(route('imports.pending.accounts', $token))->assertSessionHasErrors('form');

        $this->post(route('imports.pending.accounts.store', $token), ['account' => [1 => (string) $visa->id, 2 => (string) $emg->id], 'remember' => [1 => '1', 2 => '1']])
            ->assertRedirect(route('imports.pending.review', $token));

        // The bank's balance beside Keep's, read-only (KM12).
        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee("The bank says \u{2212}\$1,284.57 on Oct 23, 2026. After this import, Keep's balance on that day is \u{2212}\$1,284.57. They agree.");

        $import = $this->commit($token);
        $this->assertSame(15, $import->added_count);
        $this->assertSame(2, AccountOfxId::query()->count());

        // The next file from these accounts is matched without asking.
        $this->at('2026-10-24 10:00');
        $again = $this->upload('lakeshore-oct-2026.qfx', null, 'review');
        $this->get(route('imports.pending.review', $again))->assertOk()->assertSee('Rows Keep already has')->assertSee('Import 0 transactions');

        $this->get(route('imports.index'))->assertSee('lakeshore-oct-2026.qfx')->assertSee('Travel Rewards Visa and Emergency Fund')->assertSee('15 added (');
    }

    public function test_an_ofx_account_can_become_a_new_account_or_be_skipped(): void
    {
        $token = $this->upload('lakeshore-oct-2026.qfx', null, 'accounts');

        $this->post(route('imports.pending.accounts.store', $token), [
            'account' => [1 => 'skip', 2 => 'new'],
            'new_name' => [2 => 'Rainy day savings'], 'new_kind' => [2 => 'savings'],
            'remember' => [2 => '1'],
        ])->assertRedirect(route('imports.pending.review', $token));

        $this->get(route('imports.pending.review', $token))->assertOk()->assertSee('into no account (skipped)')->assertSee('into Rainy day savings');

        $import = $this->commit($token);
        $new = Account::query()->where('name', 'Rainy day savings')->sole();
        $this->assertSame(AccountKind::Savings, $new->kind);
        $this->assertSame(0, Transaction::query()->where('account_id', $this->made['visa']->id)->count());
        $this->assertGreaterThan(0, Transaction::query()->where('account_id', $new->id)->count());
        $this->assertSame(1, AccountOfxId::query()->where('account_id', $new->id)->count());
        $this->assertSame(1, $import->account_skipped_count > 0 ? 1 : 0);
    }

    public function test_what_the_first_step_refuses(): void
    {
        // A CSV file must be given its account.
        $this->post(route('imports.upload'), ['file' => $this->file('northfield-checking-sep-2026.csv'), 'account' => 'auto'])
            ->assertSessionHasErrors(['account' => 'A CSV file does not say which account it is for. Choose the account.']);

        // A file that is not a statement.
        $this->post(route('imports.upload'), ['file' => $this->file('refused-sign-in-page.ofx'), 'account' => 'auto'])
            ->assertSessionHasErrors('file');

        $this->post(route('imports.upload'), ['account' => 'auto'])->assertSessionHasErrors(['file' => 'Choose the statement file you downloaded.']);

        $this->assertSame(0, Import::query()->count());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.PendingImports::FOLDER.DIRECTORY_SEPARATOR.'*') ?: []);
    }

    public function test_a_waiting_file_is_only_its_owners_and_can_be_cancelled(): void
    {
        $token = $this->upload('northfield-checking-sep-2026.csv', $this->made['chk']->id, 'columns');

        $else = User::query()->create(['name' => 'Someone Else', 'email' => 'else@example.test', 'password' => 'not-a-real-password-2']);
        HouseholdPerson::query()->create(['user_id' => $else->id, 'role' => Role::Member, 'active' => true]);
        $this->actingAs($else);
        $this->get(route('imports.pending.columns', $token))->assertNotFound();
        $this->get(route('imports.pending.review', $token))->assertNotFound();

        $this->actingAs(User::query()->where('email', 'dana@example.test')->sole());
        $this->delete(route('imports.pending.cancel', $token))->assertRedirect(route('imports.index'));
        $this->get(route('imports.pending.columns', $token))->assertNotFound();
        $this->assertSame(0, Import::query()->count());
    }

    // ---------------------------------------------------------------------

    private function file(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($this->sample($name)));
    }

    /** Choose a file on the first step; returns the waiting file's name from the step it goes to. */
    private function upload(string $name, ?int $accountId, string $step): string
    {
        $response = $this->post(route('imports.upload'), ['file' => $this->file($name), 'account' => $accountId === null ? 'auto' : (string) $accountId]);
        $response->assertSessionHasNoErrors()->assertRedirect();

        $this->assertMatchesRegularExpression('#/imports/pending/[0-9a-f]{32}/'.$step.'$#', (string) $response->headers->get('Location'));

        return (string) preg_replace('#^.*/imports/pending/([0-9a-f]{32})/.*$#', '$1', (string) $response->headers->get('Location'));
    }

    /** @param array<string, mixed> $choices */
    private function commit(string $token, array $choices = []): Import
    {
        /** @var TestResponse $response */
        $response = $this->post(route('imports.pending.commit', $token), $choices);
        $response->assertSessionHasNoErrors();
        $import = Import::query()->orderByDesc('id')->firstOrFail();
        $response->assertRedirect(route('imports.show', $import));

        return $import;
    }

    /**
     * The column step's fields as Keep guessed them.
     *
     * @return array<string, string>
     */
    private function guessedColumns(string $name, Account $account): array
    {
        $columns = app(ImportService::class)->preview(ImportRequest::fromFile($this->sample($name), $account->id))->columns;
        $this->assertInstanceOf(CsvColumns::class, $columns);

        return array_filter([
            'amounts' => $columns->amountStyle,
            'out' => $columns->out,
            'in' => $columns->in,
            'amount' => $columns->amount,
            'date' => $columns->date,
            'format' => $columns->dateFormat->value,
            'payee' => $columns->payee,
            'memo' => $columns->memo,
        ], static fn (?string $value): bool => $value !== null);
    }

    private function importDirectly(string $name, Account $account): Import
    {
        $request = ImportRequest::fromFile($this->sample($name), $account->id);

        return app(ImportService::class)->commit($request->with(['columns' => app(ImportService::class)->preview($request)->columns]));
    }
}

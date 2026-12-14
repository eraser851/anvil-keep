<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\History\Action;
use App\Imports\ImportService;
use App\Invest\ActivityService;
use App\Invest\CashLegs;
use App\Invest\Lots;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\Import;
use App\Models\Security;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, the follow-up to step 10 (plan section G, decision (ee)): an
 * activity file is recorded as an import of its own kind, listed by account
 * under Plan › Investments › Activity › Imports, and undone as a whole through
 * the activity service: one database transaction, one history batch, both
 * halves of a transfer it added, its cash with it. Refused, naming the
 * activity, when what is left doesn't add up; asking first when its cash is
 * on a finished reconciliation; activities changed since the import go too,
 * listed first; activity typed by hand stays. Statement imports' pages and
 * undo leave an activity file alone. No request leaves Keep.
 */
class ActivityImportUndoTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private Account $brokerage;

    private Security $qrtz;

    private const FILE = "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,5,-300.00\n2026-06-15,Dividend,QRTZ,,4.10\n2026-07-01,Sell,QRTZ,-3,200.00\n";

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->brokerage = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $this->qrtz = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
    }

    /** An opening position typed by hand: 10 QRTZ acquired Jan 10, 2025, basis $500.00. */
    private function openingByHand(): int
    {
        return app(ActivityService::class)->add(['account_id' => $this->brokerage->id, 'kind' => 'opening', 'date' => '2025-10-31', 'acquired_on' => '2025-01-10', 'security_id' => $this->qrtz->id, 'quantity' => '10', 'basis_minor' => 50000]);
    }

    /**
     * A file through the screens: the file, the columns and actions, the button.
     *
     * @param  list<string>  $actions
     * @param  array<string, mixed>  $columns
     */
    private function import(Account $account, string $csv, array $actions, array $columns = [], string $name = 'activity.csv'): Import
    {
        $upload = $this->post(route('plan.investments.activity.import.upload'), ['account' => $account->id, 'file' => UploadedFile::fake()->createWithContent($name, $csv)]);
        preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $m);
        $token = $m[1] ?? '';

        if (str_contains((string) $upload->headers->get('Location'), '/map')) {
            $this->post(route('plan.investments.activity.import.map.store', $token), ($columns ?: ['col_date' => 'Date', 'col_action' => 'Action', 'col_symbol' => 'Symbol', 'col_quantity' => 'Quantity', 'col_amount' => 'Amount']) + [
                'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'action' => $actions, 'remember' => '1',
            ])->assertSessionHasNoErrors();
        }

        $this->post(route('plan.investments.activity.import.commit', $token))->assertSessionHasNoErrors();

        return Import::query()->activityFiles()->orderByDesc('id')->firstOrFail();
    }

    /** What an undo must put back: the activity, the lots and pieces (their ids apart), every transaction. */
    private function state(): array
    {
        $plain = static fn ($rows, array $drop = ['id']): array => $rows->map(static fn (object $r): array => array_diff_key((array) $r, array_flip($drop)))->all();

        return [
            'activities' => DB::table('investment_activities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'lots' => $plain(DB::table('lots')->orderBy('origin_activity_id')->orderBy('account_id')->get()),
            'pieces' => $plain(DB::table('sale_pieces')->orderBy('sale_activity_id')->orderBy('origin_activity_id')->get()),
            'transactions' => Transaction::query()->orderBy('id')->get(['id', 'account_id', 'date', 'amount_minor', 'payee', 'investment_activity_id'])->toArray(),
            'picks' => DB::table('lot_picks')->count(),
        ];
    }

    public function test_an_activity_file_is_listed_by_account_and_undone_as_a_whole(): void
    {
        $this->openingByHand();
        $before = $this->state();

        $file = $this->import($this->brokerage, self::FILE, ['buy', 'dividend', 'sell']);
        $this->assertSame([Import::ACTIVITY, 'activity.csv', 3, 3, $this->brokerage->id], [$file->kind, $file->file_name, $file->row_count, $file->added_count, $file->account_id]);
        $ids = DB::table('investment_activities')->where('import_id', $file->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(3, $ids);
        $this->assertSame(1, DB::table('investment_activities')->whereNull('import_id')->count(), 'the opening position typed by hand is no file\'s');
        $this->assertSame(3, DB::table('activity_history')->where('action', Action::ACTIVITY_ADDED)->where('import_id', $file->id)->count());

        // Listed for the account, and from the review's and Spending › Imports' pointers; not a statement.
        $this->get(route('plan.investments.activity', ['account' => $this->brokerage->id]))->assertOk()->assertSee('Past imports');
        $this->get(route('plan.investments.activity.imports', ['account' => $this->brokerage->id]))->assertOk()
            ->assertSee('Past activity imports')->assertSee('activity.csv')->assertSee('3 rows imported')->assertSee('Harborview Brokerage')
            ->assertSee(route('plan.investments.activity.imports.undo', $file->id))->assertSee('It is not tax or investment advice.');
        $other = $this->account('Retirement IRA', AccountKind::Retirement, '0', '2025-10-31');
        $this->get(route('plan.investments.activity.imports', ['account' => $other->id]))->assertOk()->assertSee('No activity files imported into this account')->assertDontSee('activity.csv');
        $this->get(route('imports.index'))->assertOk()->assertDontSee('activity.csv')->assertSee('Plan › Investments › Activity › Imports');
        $this->get(route('imports.show', $file))->assertNotFound();
        $this->get(route('imports.undo', $file))->assertNotFound();
        $this->post(route('imports.undo.store', $file))->assertNotFound();
        try {
            app(ImportService::class)->undo($file);
            $this->fail('A statement\'s undo leaves an activity file alone.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('Plan › Investments › Activity › Imports', $e->getMessage());
        }
        $this->assertSame(1, Artisan::call('keep:undo-import', ['import' => $file->id, '--confirm' => true]));
        $this->assertSame(3, DB::table('investment_activities')->where('import_id', $file->id)->count());

        // The confirm page: what goes, nothing refused, nothing reconciled; nothing changes on it.
        $this->get(route('plan.investments.activity.imports.undo', $file->id))->assertOk()
            ->assertSee('Undo this activity file?')->assertSee('3 activities, in Harborview Brokerage; 3 cash rows')
            ->assertSee('Undo this file')->assertSee('Keep the file')->assertDontSee('can\'t be undone as things are', false)->assertDontSee('changed since the import')
            ->assertSee('It is not tax or investment advice.');
        $this->assertSame(3, DB::table('investment_activities')->where('import_id', $file->id)->count());

        // The undo: everything the file added goes, in one batch; the rest is as it was.
        $history = DB::table('activity_history')->max('id');
        $this->post(route('plan.investments.activity.imports.undo.store', $file->id))
            ->assertRedirect(route('plan.investments.activity.imports', ['account' => $this->brokerage->id]))
            ->assertSessionHas('status', 'Undid the import of activity.csv: removed 3 activities.');
        $this->assertEquals($before, $this->state());
        $this->assertSame([], app(CashLegs::class)->problems());
        $this->assertEquals(app(Lots::class)->replay()->lots, app(Lots::class)->rebuild()->lots);
        $entries = DB::table('activity_history')->where('id', '>', $history)->get();
        $this->assertCount(1, $entries->pluck('batch')->unique(), 'one history batch');
        $this->assertSame($ids, $entries->where('action', Action::ACTIVITY_REMOVED)->pluck('subject_id')->map(fn ($id) => (int) $id)->sort()->values()->all());
        $this->assertSame([$file->id], $entries->where('action', Action::ACTIVITY_REMOVED)->pluck('import_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame(1, $entries->where('action', Action::ACTIVITY_FILE_UNDONE)->count());
        $file->refresh();
        $this->assertSame([true, 3], [$file->isUndone(), $file->removed_count]);
        $this->get(route('plan.investments.activity.imports', ['account' => $this->brokerage->id]))->assertOk()->assertSee('3 rows removed')->assertSee('Undone');
        $this->post(route('plan.investments.activity.imports.undo.store', $file->id))->assertSessionHasErrors(['form']);

        // The same file again imports as new.
        $again = $this->import($this->brokerage, self::FILE, ['buy', 'dividend', 'sell']);
        $this->assertNotSame($file->id, $again->id);
        $this->assertSame(3, DB::table('investment_activities')->where('import_id', $again->id)->count());
    }

    public function test_undo_is_refused_naming_the_activity_when_what_is_left_would_not_add_up(): void
    {
        $file = $this->import($this->brokerage, "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,10,-600.00\n", ['buy']);
        $service = app(ActivityService::class);
        $sale = $service->add(['account_id' => $this->brokerage->id, 'kind' => 'sell', 'date' => '2026-08-03', 'security_id' => $this->qrtz->id, 'quantity' => '8', 'amount_minor' => 52000]);
        $state = $this->state();

        $this->get(route('plan.investments.activity.imports.undo', $file->id))->assertOk()
            ->assertSee('It can\'t be undone as things are', false)
            ->assertSee('Without this file, the sale of QRTZ on Aug 3, 2026 in Harborview Brokerage would be refused: 8.000000 is more than the', false)
            ->assertSee('Remove or change that activity first, then undo the file.')
            ->assertDontSee('Undo this file</button>', false);
        $this->post(route('plan.investments.activity.imports.undo.store', $file->id))
            ->assertRedirect(route('plan.investments.activity.imports.undo', $file->id))->assertSessionHasErrors(['form']);
        $this->assertStringContainsString('the sale of QRTZ on Aug 3, 2026 in Harborview Brokerage would be refused', (string) session('errors')->first('form'));
        $this->assertEquals($state, $this->state());
        $this->assertFalse($file->refresh()->isUndone());

        // A sale that names one of the file's lots among its chosen lots is refused the same way.
        $service->remove($sale);
        $this->openingByHand();
        $buy = (int) DB::table('investment_activities')->where('import_id', $file->id)->value('id');
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'sell', 'date' => '2026-08-03', 'security_id' => $this->qrtz->id, 'quantity' => '2', 'amount_minor' => 13000], [['origin' => $buy, 'quantity' => '2']]);
        $this->get(route('plan.investments.activity.imports.undo', $file->id))->assertOk()
            ->assertSee('Without this file, the sale of QRTZ on Aug 3, 2026 in Harborview Brokerage would be refused: its chosen lots name a lot made by an activity being removed.');
        $this->assertSame(1, DB::table('investment_activities')->where('import_id', $file->id)->count());
    }

    public function test_activities_changed_since_the_import_go_with_it_and_are_listed_first(): void
    {
        $opening = $this->openingByHand();
        $file = $this->import($this->brokerage, self::FILE, ['buy', 'dividend', 'sell']);
        $service = app(ActivityService::class);
        $dividend = (int) DB::table('investment_activities')->where('import_id', $file->id)->where('kind', 'dividend')->value('id');
        $sale = (int) DB::table('investment_activities')->where('import_id', $file->id)->where('kind', 'sell')->value('id');
        $service->change($dividend, ['amount_minor' => 420, 'memo' => 'Corrected']);
        $service->change($sale, [], [['origin' => $opening, 'quantity' => '3']]);
        // An activity typed by hand after the import stays.
        $byHand = $service->add(['account_id' => $this->brokerage->id, 'kind' => 'interest', 'date' => '2026-09-30', 'amount_minor' => 837]);

        $this->get(route('plan.investments.activity.imports.undo', $file->id))->assertOk()
            ->assertSee('2 of them were changed since the import')
            ->assertSee('The dividend of QRTZ on Jun 15, 2026 in Harborview Brokerage: changed.')
            ->assertSee('The sale of QRTZ on Jul 1, 2026 in Harborview Brokerage: its lots were chosen.')
            ->assertSee('so they go too');

        $this->post(route('plan.investments.activity.imports.undo.store', $file->id))->assertSessionHasNoErrors();
        $this->assertSame([$opening, $byHand], DB::table('investment_activities')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, DB::table('lot_picks')->count());
        $this->assertSame(2, (int) json_decode((string) DB::table('activity_history')->where('action', Action::ACTIVITY_FILE_UNDONE)->value('new_values'), true)['changed_since']);
        $this->assertSame([], app(CashLegs::class)->problems());
    }

    public function test_cash_on_a_finished_reconciliation_asks_first(): void
    {
        $this->openingByHand();
        $file = $this->import($this->brokerage, self::FILE, ['buy', 'dividend', 'sell']);
        $reconcile = app(ReconciliationService::class);
        $statement = $reconcile->start($this->brokerage, '2026-07-31', Money::of('9904.10'));
        $reconcile->saveTicks($statement, Transaction::query()->where('account_id', $this->brokerage->id)->pluck('id')->all());
        $reconcile->finish($statement);
        $this->assertNull($statement->refresh()->changed_at);

        // The button without the answer goes back to the page that asks; nothing goes.
        $this->post(route('plan.investments.activity.imports.undo.store', $file->id))->assertRedirect(route('plan.investments.activity.imports.undo', $file->id));
        $this->assertSame(3, DB::table('investment_activities')->where('import_id', $file->id)->count());
        $this->get(route('plan.investments.activity.imports.undo', $file->id))->assertOk()
            ->assertSee('Some of its cash is reconciled.')->assertSee('Buy QRTZ, −$300.00 on May 1, 2026 in Harborview Brokerage')
            ->assertSee('Undo it anyway')->assertSee('Keep it as reconciled')->assertSee('name="reconciled_ok" value="1"', false);

        $this->post(route('plan.investments.activity.imports.undo.store', $file->id), ['reconciled_ok' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('investment_activities')->where('import_id', $file->id)->count());
        $this->assertNotNull($statement->refresh()->changed_at, 'the statement is marked "Changed since"');
    }

    public function test_a_transfer_the_file_added_goes_with_both_halves(): void
    {
        $exchange = $this->account('Coin exchange', AccountKind::CryptoExchange, '5000.00', '2025-10-31');
        $wallet = $this->account('Hardware wallet', AccountKind::CryptoWallet, '0', '2025-10-31');
        app(Securities::class)->add('BTC', 'Bitcoin', SecurityType::Crypto, 8);
        $csv = "Date,Type,Asset,Amount,Value\n2026-05-01,Buy,BTC,0.1,5000.00\n2026-06-01,Withdrawal,BTC,-0.05,\n";
        $file = $this->import($exchange, $csv, ['buy', 'transfer_out'], [
            'col_date' => 'Date', 'col_action' => 'Type', 'col_symbol' => 'Asset', 'col_quantity' => 'Amount', 'col_value' => 'Value', 'transfer_account' => $wallet->id,
        ], 'exchange.csv');
        $this->assertSame([2, 1], [
            DB::table('investment_activities')->where('import_id', $file->id)->where('account_id', $exchange->id)->count(),
            DB::table('investment_activities')->where('import_id', $file->id)->where('account_id', $wallet->id)->count(),
        ]);

        // The wallet's half came from the file: it is listed under the wallet too.
        $this->get(route('plan.investments.activity.imports', ['account' => $wallet->id]))->assertOk()->assertSee('exchange.csv')->assertSee('Coin exchange and Hardware wallet');
        $this->get(route('plan.investments.activity.imports.undo', $file->id))->assertOk()->assertSee('3 activities, in Coin exchange and Hardware wallet');

        $this->post(route('plan.investments.activity.imports.undo.store', $file->id))->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [DB::table('investment_activities')->count(), DB::table('lots')->count()]);
        $this->assertSame(0, Transaction::query()->whereNotNull('investment_activity_id')->count());
    }

    public function test_the_service_removes_many_in_one_transaction_and_keeps_nothing_when_refused(): void
    {
        $service = app(ActivityService::class);
        $buy = $service->add(['account_id' => $this->brokerage->id, 'kind' => 'buy', 'date' => '2026-05-01', 'security_id' => $this->qrtz->id, 'quantity' => '10', 'amount_minor' => 60000]);
        $sale = $service->add(['account_id' => $this->brokerage->id, 'kind' => 'sell', 'date' => '2026-06-01', 'security_id' => $this->qrtz->id, 'quantity' => '4', 'amount_minor' => 26000]);
        $state = $this->state();

        try {
            $service->removeMany([$buy]);
            $this->fail('Removing the buy alone leaves the sale short.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('Sell on Jun 1, 2026', $e->getMessage());
        }
        $this->assertEquals($state, $this->state());

        $this->assertSame([$buy, $sale], $service->removeMany([$sale, $buy]));
        $this->assertSame([0, 0, 0], [DB::table('investment_activities')->count(), DB::table('lots')->count(), Transaction::query()->whereNotNull('investment_activity_id')->count()]);
        $this->assertSame([], $service->removeMany([]));
    }
}

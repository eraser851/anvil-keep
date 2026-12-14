<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Invest\ActivityFiles\ActivityMappings;
use App\Invest\ActivityService;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\Security;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, step 10: Plan › Investments › Activity › Import on a small
 * household made in the test (mockups YM27 to YM29). The first step's empty
 * state and its refusals; a file the replay refuses as a whole keeps nothing
 * and names the line, on the review before the button and on the button;
 * a duplicate imported anyway; a symbol Keep doesn't know left out and never
 * added; a refused coin trade imported once its value is typed, and a typed
 * value that isn't a number refused under its field; the columns remembered
 * per account; cancelling; ActivityService::addMany() keeping nothing when one
 * entry is refused. No request leaves Keep.
 */
class ActivityImportScreensTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private Account $brokerage;

    private Security $qrtz;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->brokerage = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $this->qrtz = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
    }

    private function upload(Account $account, string $content, string $name = 'activity.csv'): TestResponse
    {
        return $this->from(route('plan.investments.activity.import'))->post(route('plan.investments.activity.import.upload'), ['account' => $account->id, 'file' => UploadedFile::fake()->createWithContent($name, $content)]);
    }

    private static function token(TestResponse $response): string
    {
        preg_match('~/import/([0-9a-f]{32})/~', (string) $response->headers->get('Location'), $m);

        return $m[1] ?? '';
    }

    /** @param array<string, mixed> $extra */
    private function map(string $token, array $actions, array $extra = []): TestResponse
    {
        return $this->from(route('plan.investments.activity.import.map', $token))->post(route('plan.investments.activity.import.map.store', $token), $extra + [
            'col_date' => 'Date', 'col_action' => 'Action', 'col_symbol' => 'Symbol', 'col_quantity' => 'Quantity', 'col_amount' => 'Amount',
            'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'action' => $actions, 'remember' => '1',
        ]);
    }

    public function test_the_first_step_needs_an_investment_account_and_a_file(): void
    {
        $this->get(route('plan.investments.activity.import'))->assertOk()
            ->assertSee('Harborview Brokerage')->assertSee('It is not tax or investment advice.');
        $checking = $this->account('Everyday Checking');
        $this->from(route('plan.investments.activity.import'))->post(route('plan.investments.activity.import.upload'), ['account' => $checking->id])
            ->assertRedirect(route('plan.investments.activity.import'))->assertSessionHasErrors(['account', 'file']);
        $this->upload($this->brokerage, "Date,Action\n")->assertSessionHasErrors(['file']);
        $this->get(route('plan.investments.activity', ['account' => $this->brokerage->id]))->assertOk()->assertSee('Import activity');
    }

    public function test_a_file_the_replay_refuses_keeps_nothing_and_names_the_line(): void
    {
        $csv = "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,10,-600.00\n2026-06-01,Sell,QRTZ,-15,915.00\n2026-06-15,Dividend,QRTZ,,4.10\n";
        $token = self::token($this->upload($this->brokerage, $csv));
        $this->map($token, ['buy', 'sell', 'dividend'])->assertSessionHasNoErrors();
        $this->get(route('plan.investments.activity.import.review', $token))->assertOk()
            ->assertSee('This file can\'t be imported as it is.', false)
            ->assertSee('Line 3 (Sell QRTZ on Jun 1, 2026) can&#039;t be imported.', false)
            ->assertSee('Nothing was imported')
            ->assertSee('The import stops here')
            ->assertDontSee('Import 3 rows');
        $this->assertSame(0, DB::table('investment_activities')->count());

        // The button, pressed anyway: refused, nothing kept, the line named.
        $this->post(route('plan.investments.activity.import.commit', $token))->assertRedirect(route('plan.investments.activity.import.review', $token))->assertSessionHasErrors(['form']);
        $this->assertSame([0, 0, 0], [DB::table('investment_activities')->count(), DB::table('lots')->count(), DB::table('transactions')->whereNotNull('investment_activity_id')->count()]);
        $this->assertStringContainsString('Line 3 (Sell QRTZ on Jun 1, 2026)', (string) session('errors')->first('form'));
    }

    public function test_a_duplicate_can_be_imported_anyway_and_an_unknown_symbol_is_never_added(): void
    {
        $csv = "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,2,-120.00\n2026-05-01,Buy,QRTZ,2,-120.00\n2026-05-05,Buy,ZZZQ,1,-1.00\n";
        $token = self::token($this->upload($this->brokerage, $csv));
        $this->map($token, ['buy'])->assertSessionHasNoErrors();
        $this->get(route('plan.investments.activity.import.review', $token))->assertOk()
            ->assertSee('<strong>1</strong> to import', false)->assertSee('Duplicate of line 2: left out')
            ->assertSee('ZZZQ isn&#039;t a security in Keep', false)->assertSee('Import 1 row');

        $this->post(route('plan.investments.activity.import.review.store', $token), ['keep' => [3 => '1']])->assertRedirect(route('plan.investments.activity.import.review', $token));
        $this->get(route('plan.investments.activity.import.review', $token))->assertOk()->assertSee('<strong>2</strong> to import', false)->assertSee('Import 2 rows');
        $this->post(route('plan.investments.activity.import.commit', $token), ['keep' => [3 => '1']])->assertSessionHasNoErrors();

        $this->assertSame(['2.000000', '2.000000'], DB::table('investment_activities')->orderBy('id')->pluck('quantity')->map(fn ($q) => (string) $q)->all());
        $this->assertSame([2, 3], DB::table('investment_activities')->orderBy('id')->pluck('import_line')->map(fn ($l) => (int) $l)->all());
        $this->assertSame(['QRTZ'], Security::query()->pluck('symbol')->all(), 'An unknown symbol is never added from a file.');

        // The columns are remembered for the account: the same file goes straight to the review, all already in Keep.
        $this->assertNotNull(app(ActivityMappings::class)->remembered($this->brokerage->id));
        $again = $this->upload($this->brokerage, $csv);
        $again->assertRedirect(route('plan.investments.activity.import.review', self::token($again)));
        $this->get(route('plan.investments.activity.import.review', self::token($again)))->assertOk()
            ->assertSee('<strong>0</strong> to import', false)->assertSee('<strong>2</strong> already in Keep, left out', false);
    }

    public function test_a_refused_coin_trade_imports_once_its_value_is_typed(): void
    {
        $exchange = $this->account('Coin exchange', AccountKind::CryptoExchange, '5000.00', '2025-10-31');
        $securities = app(Securities::class);
        $btc = $securities->add('BTC', 'Bitcoin', SecurityType::Crypto, 8);
        $eth = $securities->add('ETH', 'Ether', SecurityType::Crypto, 18);
        $csv = "Date,ID,Type,Asset,Amount,Value,To Asset,To Amount\n2026-05-01,T1,Buy,BTC,0.01,1000.00,,\n2026-06-01,T2,Convert,BTC,-0.005,,ETH,0.2\n";
        $upload = $this->upload($exchange, $csv, 'exchange.csv');
        $token = self::token($upload);
        $upload->assertRedirect(route('plan.investments.activity.import.map', $token));
        $this->from(route('plan.investments.activity.import.map', $token))->post(route('plan.investments.activity.import.map.store', $token), [
            'col_date' => 'Date', 'col_id' => 'ID', 'col_action' => 'Type', 'col_symbol' => 'Asset', 'col_quantity' => 'Amount', 'col_value' => 'Value',
            'col_other_symbol' => 'To Asset', 'col_other_quantity' => 'To Amount', 'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'action' => ['buy', 'trade'],
        ])->assertSessionHasNoErrors();

        $this->get(route('plan.investments.activity.import.review', $token))->assertOk()
            ->assertSee('Refused: Coin for coin needs a dollar value.')->assertSee('Dollar value of the trade')->assertSee('Import 1 row');

        // Not a number: refused under its field, nothing added.
        $this->post(route('plan.investments.activity.import.commit', $token), ['values' => [3 => 'lots']])->assertRedirect(route('plan.investments.activity.import.review', $token))->assertSessionHasErrors(['values.3']);
        $this->assertSame(0, DB::table('investment_activities')->count());
        $this->get(route('plan.investments.activity.import.review', $token))->assertOk()->assertSee('id="value-3-error"', false)->assertSee('aria-invalid="true"', false);

        $this->post(route('plan.investments.activity.import.commit', $token), ['values' => [3 => '520.00']])->assertSessionHasNoErrors();
        $trade = DB::table('investment_activities')->where('kind', 'trade')->first();
        $this->assertNotNull($trade);
        $this->assertSame([$btc->id, '0.00500000', $eth->id, '0.200000000000000000', 52000, 'T2', 3], [(int) $trade->security_id, (string) $trade->quantity, (int) $trade->other_security_id, (string) $trade->other_quantity, (int) $trade->amount_minor, (string) $trade->external_id, (int) $trade->import_line]);
    }

    public function test_cancelling_adds_nothing(): void
    {
        $token = self::token($this->upload($this->brokerage, "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,2,-120.00\n"));
        $this->delete(route('plan.investments.activity.import.cancel', $token))->assertRedirect(route('plan.investments.activity'));
        $this->get(route('plan.investments.activity.import.map', $token))->assertNotFound();
        $this->assertSame(0, DB::table('investment_activities')->count());
    }

    public function test_add_many_keeps_nothing_when_one_entry_is_refused(): void
    {
        $service = app(ActivityService::class);
        $history = DB::table('activity_history')->count();
        $entries = [
            7 => ['fields' => ['account_id' => $this->brokerage->id, 'kind' => 'buy', 'date' => '2026-05-01', 'security_id' => $this->qrtz->id, 'quantity' => '10', 'amount_minor' => 60000]],
            9 => ['fields' => ['account_id' => $this->brokerage->id, 'kind' => 'sell', 'date' => '2026-06-01', 'security_id' => $this->qrtz->id, 'quantity' => '11', 'amount_minor' => 70000]],
        ];
        try {
            $service->addMany($entries);
            $this->fail('A sale of more than is held is refused.');
        } catch (KeepException $e) {
            $this->assertSame(9, $e->key ?? null);
            $this->assertStringContainsString('Sell on Jun 1, 2026', $e->getMessage());
        }
        $this->assertSame([0, 0, 0], [DB::table('investment_activities')->count(), DB::table('lots')->count(), DB::table('activity_history')->count() - $history]);

        $entries[9]['fields']['quantity'] = '4';
        $made = $service->addMany($entries);
        $this->assertSame([7, 9], array_keys($made));
        $this->assertSame(2, DB::table('investment_activities')->count());
    }
}

<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Invest\ActivityService;
use App\Invest\PriceFiles\PositionsChecks;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\Security;
use App\Settings\HouseholdSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, decision (yyy): a positions file whose quantities are too large to
 * keep (over the 64 KB a setting holds on MySQL and MariaDB, even without its
 * line numbers) says so, in plain words, in the import's result and on
 * Holdings, instead of leaving no warning. Only a small marker is kept (its
 * name, its day, "too large"), never the oversized data; its prices are still
 * imported; a later file that fits replaces the marker.
 */
class PositionsFileTooLargeTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private const TOO_LARGE_AT_IMPORT = 'The file is too large for Keep to keep its quantities to compare later, so Holdings will not warn of a difference from it; its prices were still imported.';

    private const TOO_LARGE_ON_HOLDINGS = 'was too large for Keep to keep its quantities to compare, so Holdings can\'t check them against it. Its prices were still imported.';

    private Account $brokerage;

    private Security $qrtz;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->brokerage = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $this->qrtz = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
        app(ActivityService::class)->add(['account_id' => $this->brokerage->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $this->qrtz->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);
    }

    /** Upload a positions file, map its columns and import it; the redirect after the import. */
    private function import(string $name, string $csv): TestResponse
    {
        $upload = $this->from(route('plan.investments.prices.import'))->post(route('plan.investments.prices.import.upload'), [
            'kind' => 'positions', 'account' => $this->brokerage->id, 'date' => '2026-10-15', 'file' => UploadedFile::fake()->createWithContent($name, $csv),
        ]);
        preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $m);
        $token = $m[1] ?? '';
        $this->assertNotSame('', $token, 'the upload was taken');
        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'quantity' => 'Quantity', 'price' => 'Price'])->assertRedirect();

        return $this->post(route('plan.investments.prices.import.commit', $token))->assertRedirect(route('plan.investments.prices'));
    }

    public function test_a_file_too_large_to_keep_says_so_at_import_and_on_holdings_and_keeps_only_a_marker(): void
    {
        // A first file that fits: Keep has 40 QRTZ, the file 30, so Holdings warns.
        $this->import('small.csv', "Symbol,Quantity,Price\nQRTZ,30,61.50\n");
        $this->get(route('plan.investments', ['date' => '2026-10-15']))->assertOk()
            ->assertSee('Keep has 40.000000 QRTZ, the file 30.')->assertDontSee(self::TOO_LARGE_ON_HOLDINGS, false);

        // 900 coins of 18 places, each at its longest quantity: about 70 KB kept even without line numbers.
        $csv = "Symbol,Quantity,Price\nQRTZ,40,62.00\n";
        for ($i = 1; $i <= 900; $i++) {
            $symbol = sprintf('C%04d', $i);
            app(Securities::class)->add($symbol, 'Coin '.$i, SecurityType::Crypto, 18);
            $csv .= "{$symbol},999999999999999.999999999999999999,0.01\n";
        }

        $this->import('everything.csv', $csv);
        $this->get(route('plan.investments.prices'))->assertOk()
            ->assertSee(e(self::TOO_LARGE_AT_IMPORT), false)
            ->assertSee('900 quantities differ from Keep&#039;s, as the check listed.', false);

        // Its prices were imported; only a small marker is kept, not the quantities, and not the first file's.
        $this->assertSame('62.000000000000', (string) DB::table('security_prices')->where('security_id', $this->qrtz->id)->where('date', '2026-10-15')->value('price'));
        $this->assertSame(901, DB::table('security_prices')->where('date', '2026-10-15')->count());
        $kept = (string) app(HouseholdSettings::class)->get(PositionsChecks::name($this->brokerage->id));
        $this->assertSame('{"file_name":"everything.csv","date":"2026-10-15","too_large":true}', $kept);
        $this->assertSame(['file_name' => 'everything.csv', 'date' => '2026-10-15', 'too_large' => true, 'differences' => []], app(PositionsChecks::class)->check($this->brokerage->id));

        $this->get(route('plan.investments', ['date' => '2026-10-15']))->assertOk()
            ->assertSee("Harborview Brokerage's last positions file, everything.csv of Oct 15, 2026, ".self::TOO_LARGE_ON_HOLDINGS, false)
            ->assertDontSee('Keep has 40.000000 QRTZ, the file 30.')
            ->assertDontSee('The positions file says');

        // A later file that fits replaces the marker: the note goes, a difference shows again.
        $this->import('small-again.csv', "Symbol,Quantity,Price\nQRTZ,35,62.00\n");
        $this->get(route('plan.investments.prices'))->assertOk()->assertDontSee(e(self::TOO_LARGE_AT_IMPORT), false);
        $this->get(route('plan.investments', ['date' => '2026-10-15']))->assertOk()
            ->assertSee('Keep has 40.000000 QRTZ, the file 35.')
            ->assertDontSee(self::TOO_LARGE_ON_HOLDINGS, false);
    }

    public function test_the_marker_fits_any_engine_and_a_damaged_setting_is_no_check(): void
    {
        $marker = PositionsChecks::tooLarge(str_repeat('é', 400).'.csv', '2026-10-15');
        $this->assertLessThan(2000, strlen($marker));
        $this->assertLessThanOrEqual(PositionsChecks::MAX_BYTES, strlen($marker));

        $settings = app(HouseholdSettings::class);
        $name = PositionsChecks::name($this->brokerage->id);
        $settings->set($name, '{"file_name":"x.csv","date":"2026-10-15","too_large":"yes"}');
        $this->assertNull(app(PositionsChecks::class)->check($this->brokerage->id), 'only a true marker counts');
        $settings->set($name, '{"file_name":"x.csv","date":"2026-10-15"}');
        $this->assertNull(app(PositionsChecks::class)->check($this->brokerage->id));
    }
}

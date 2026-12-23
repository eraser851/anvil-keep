<?php

namespace Tests\Feature\Invest;

use App\Invest\Activity;
use App\Invest\HoldingValue;
use App\Invest\Lot;
use App\Invest\Lots;
use App\Invest\PriceFiles\PriceFileMappings;
use App\Invest\Prices;
use App\Invest\Replay;
use App\Invest\UnrealizedTotal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 9, against the fixture (tests/Support/HouseholdInvest): the
 * household's investments written into Keep's tables, then its sample price
 * file and its brokerage's positions file brought in through the Prices
 * screens (choose the file, match the columns, the preview, the button), as
 * a person would. expected.json's "imports" section says what each file
 * does; its month-end values and its unrealized gains of October 31, 2026
 * ($27,154.53 value, $23,428.59 basis, $3,725.94 gain, 15.9%) are then worked
 * out from the prices that came in that way, not from the file read directly:
 * QRTZ on March 31, 2026 at February 28's price, and LNTN (LNMG from August)
 * never priced, at cost.
 */
class PriceFilesFixtureTest extends TestCase
{
    use RunsOnEngines;

    /** @var array{accounts: array<string, int>, securities: array<string, int>, activities: array<string, int>} */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00', 'UTC'));
        $this->ids = InvestFixture::insert();
        app(Lots::class)->rebuild();
    }

    private function sample(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents(base_path('tests/Support/HouseholdInvest/samples/'.$name)));
    }

    private static function token(TestResponse $response): string
    {
        preg_match('~/import/([0-9a-f]{32})/~', (string) $response->headers->get('Location'), $m);

        return $m[1] ?? '';
    }

    /** The price file through the screens, the first time: the columns step, the preview, the button. */
    private function importThePriceFile(): string
    {
        $upload = $this->post(route('plan.investments.prices.import.upload'), ['kind' => 'prices', 'file' => $this->sample('prices.csv')]);
        $token = self::token($upload);
        $upload->assertRedirect(route('plan.investments.prices.import.columns', $token));

        // The columns, guessed from their names: Date (YYYY-MM-DD), Symbol, Price.
        $columns = $this->get(route('plan.investments.prices.import.columns', $token))->assertOk()
            ->assertSee('prices.csv')->assertSee('96 rows')->assertSee('Keep guessed each column from its name.');
        $html = (string) $columns->getContent();
        $this->assertMatchesRegularExpression('~<select id="map-date" name="date"[^>]*>.*?<option value="Date" selected~s', $html);
        $this->assertMatchesRegularExpression('~<select id="map-symbol" name="symbol"[^>]*>.*?<option value="Symbol" selected~s', $html);
        $this->assertMatchesRegularExpression('~<select id="map-price" name="price"[^>]*>.*?<option value="Price" selected~s', $html);
        $this->assertMatchesRegularExpression('~<option value="YYYY-MM-DD" selected~', $html);

        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'date' => 'Date', 'format' => 'YYYY-MM-DD', 'price' => 'Price', 'decimal' => '.', 'remember' => '1'])
            ->assertRedirect(route('plan.investments.prices.import.preview', $token));

        return $token;
    }

    public function test_the_price_file_comes_in_as_the_fixture_says(): void
    {
        $expected = InvestFixture::expected()['imports']['prices'];
        $token = $this->importThePriceFile();

        $preview = $this->get(route('plan.investments.prices.import.preview', $token))->assertOk()
            ->assertSee('<strong>95</strong> prices to add', false)
            ->assertSee('<strong>1</strong> unknown symbol, skipped', false)
            ->assertSee('ZZZQ isn\'t a security in Keep.', false)
            ->assertSee('Line 85\'s price is skipped.')
            ->assertSee('11 prices: none for March 2026')
            ->assertSee('None in this file. It stays "at cost (no price)".')
            ->assertSee('Add 95 prices')
            ->assertSee('It is not tax or investment advice.');
        $this->assertSame(0, DB::table('security_prices')->count(), 'The preview changes nothing.');
        $this->assertStringContainsString('Unknown symbol: skipped', (string) $preview->getContent());

        $this->post(route('plan.investments.prices.import.commit', $token))->assertRedirect(route('plan.investments.prices'));
        $this->get(route('plan.investments.prices'))->assertOk()->assertSee('From prices.csv: added 95 prices.')->assertSee('1 row skipped, as the preview listed.');

        $this->assertSame($expected['read'], DB::table('security_prices')->count());
        $this->assertSame(['price_csv'], DB::table('security_prices')->distinct()->pluck('source')->all());
        $symbol = array_flip($this->ids['securities']);
        $perSymbol = [];
        foreach (DB::table('security_prices')->get() as $row) {
            $perSymbol[$symbol[(int) $row->security_id]] = ($perSymbol[$symbol[(int) $row->security_id]] ?? 0) + 1;
        }
        ksort($perSymbol);
        $wanted = $expected['per_symbol'];
        ksort($wanted);
        $this->assertSame($wanted, $perSymbol);
        $this->assertSame([], array_values(array_diff($expected['never_priced'], array_keys(array_diff_key($this->ids['securities'], $perSymbol)))));

        // Stored exactly as the file wrote them, at 12 places: ETH's nine decimals and BTC's thousands.
        $price = fn (string $symbol, string $date): string => (string) DB::table('security_prices')->where('security_id', $this->ids['securities'][$symbol])->where('date', $date)->value('price');
        $this->assertSame('2712.987654321000', $price('ETH', '2026-10-31'));
        $this->assertSame('104872.350000000000', $price('BTC', '2026-10-31'));

        // The columns are remembered: the same file goes straight to the preview, where every price is already there.
        $this->assertNotNull(app(PriceFileMappings::class)->remembered('prices', null));
        $again = $this->post(route('plan.investments.prices.import.upload'), ['kind' => 'prices', 'file' => $this->sample('prices.csv')]);
        $again->assertRedirect(route('plan.investments.prices.import.preview', self::token($again)));
        $this->get(route('plan.investments.prices.import.preview', self::token($again)))->assertOk()
            ->assertSee('<strong>0</strong> prices to add', false)->assertSee('<strong>95</strong> already in Keep', false)
            ->assertSee('Nothing in this file changes a price in Keep')->assertDontSee('Add 0 prices');

        // The Prices page: the latest of each, LNTN flagged as never priced, QRTZ's March flagged.
        $this->get(route('plan.investments.prices'))->assertOk()
            ->assertSeeInOrder(['HLI', '$28.62', 'Oct 31, 2026', 'Price file'])
            ->assertSee('$2,712.987654321')->assertSee('$104,872.35')
            ->assertSeeInOrder(['LNTN', 'No price', 'Never priced: valued at cost']);
        $this->get(route('plan.investments.prices', ['security' => $this->ids['securities']['QRTZ']]))->assertOk()
            ->assertSee('QRTZ\'s prices', false)
            ->assertSeeInOrder(['Feb 28, 2026', '$58.10', 'Mar 31, 2026', 'None', 'Values on this day use Feb 28\'s', 'Apr 30, 2026', '$58.90'], false);
    }

    public function test_the_month_end_values_and_october_31_unrealized_gains_come_from_the_imported_prices(): void
    {
        $this->post(route('plan.investments.prices.import.commit', $this->importThePriceFile()));
        $this->assertSame(95, DB::table('security_prices')->count());

        $expected = InvestFixture::expected();
        $prices = app(Prices::class)->history();
        $account = $this->ids['accounts'];
        $security = $this->ids['securities'];
        $scales = DB::table('securities')->pluck('scale', 'id')->map(static fn ($s): int => (int) $s)->all();
        $checked = 0;

        foreach ($expected['month_ends'] as $end) {
            $open = $this->openLotsOn($end['date']);

            foreach ($end['accounts'] as $key => $figures) {
                $total = 0;

                foreach ($figures['holdings'] as $symbol => $h) {
                    $v = HoldingValue::of($open[Replay::key($account[$key], $security[$symbol])] ?? [], $scales[$security[$symbol]], $prices->on($security[$symbol], $end['date']), $end['date']);
                    $this->assertSame(
                        [$h['quantity'], $h['price'], $h['price_date'], $h['old_price'], $h['value'], $h['basis_open'], $h['label']],
                        [$v->quantity->toPlainString(), $v->price?->toPlainString(), $v->priceDate, $v->oldPrice, $v->value->minor(), $v->basisOpen?->minor(), $v->label],
                        "{$key} {$symbol} on {$end['date']}.",
                    );
                    $total += $v->value->minor();
                    $checked++;
                }

                $this->assertSame($figures['holdings_value'], $total, "{$key}'s holdings on {$end['date']}.");
            }
        }
        $this->assertGreaterThan(80, $checked);

        // The unpriced month: QRTZ on March 31, 2026 at February 28's $58.10, "old".
        $qrtz = $prices->on($security['QRTZ'], '2026-03-31');
        $this->assertSame(['2026-02-28', '58.100000000000'], [$qrtz['date'], $qrtz['price']->toPlainString()]);
        // Never priced: LNTN has no price on any day, so it is valued at cost.
        $this->assertNull($prices->on($security['LNTN'], '2026-10-31'));

        // October 31, 2026.
        $unrealized = $expected['unrealized'];
        $open = $this->openLotsOn($unrealized['date']);
        $values = [];
        foreach ($unrealized['holdings'] as $h) {
            $v = HoldingValue::of($open[Replay::key($account[$h['account']], $security[$h['symbol']])], $scales[$security[$h['symbol']]], $prices->on($security[$h['symbol']], $unrealized['date']), $unrealized['date']);
            $values[] = $v;
            $this->assertSame([$h['value'], $h['basis_open'], $h['gain'], $h['gain_percent'], $h['label']], [$v->value->minor(), $v->basisOpen?->minor(), $v->gain?->minor(), $v->gainPercent, $v->label], "{$h['account']} {$h['symbol']}.");
        }

        $lntn = $values[array_search(['brk', 'LNTN'], array_map(static fn (array $h): array => [$h['account'], $h['symbol']], $unrealized['holdings']), true)];
        $this->assertSame([HoldingValue::AT_COST, 41000, 0, null], [$lntn->label, $lntn->value->minor(), $lntn->gain->minor(), $lntn->gainPercent]);

        $total = UnrealizedTotal::of($values);
        $this->assertSame([2715453, 2342859, 372594, '15.9'], [$total->value->minor(), $total->basisOpen->minor(), $total->gain->minor(), $total->gainPercent]);
        $this->assertSame(array_values($unrealized['total']), [$total->value->minor(), $total->basisOpen->minor(), $total->gain->minor(), $total->gainPercent]);
    }

    public function test_the_positions_file_sets_prices_and_checks_quantities_without_changing_a_lot(): void
    {
        $expected = InvestFixture::expected()['imports']['positions'];
        $this->post(route('plan.investments.prices.import.commit', $this->importThePriceFile()));
        $activities = DB::table('investment_activities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $lots = DB::table('lots')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $transactions = DB::table('transactions')->count();
        $prices = DB::table('security_prices')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $upload = $this->post(route('plan.investments.prices.import.upload'), ['kind' => 'positions', 'account' => $this->ids['accounts']['brk'], 'date' => $expected['as_of'], 'file' => $this->sample('brokerage-positions.csv')]);
        $token = self::token($upload);
        $upload->assertRedirect(route('plan.investments.prices.import.columns', $token));

        $html = (string) $this->get(route('plan.investments.prices.import.columns', $token))->assertOk()->assertSee('Positions in Harborview Brokerage on Oct 31, 2026')->getContent();
        foreach (['symbol' => 'Symbol', 'quantity' => 'Quantity', 'price' => 'Price', 'value' => 'Market Value'] as $field => $column) {
            $this->assertMatchesRegularExpression('~<select id="map-'.$field.'" name="'.$field.'"[^>]*>.*?<option value="'.$column.'" selected~s', $html, $field);
        }

        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'quantity' => 'Quantity', 'price' => 'Price', 'value' => 'Market Value', 'decimal' => '.', 'remember' => '1'])
            ->assertRedirect(route('plan.investments.prices.import.preview', $token));

        $preview = $this->get(route('plan.investments.prices.import.preview', $token))->assertOk()
            ->assertSee('positions in Harborview Brokerage on Oct 31, 2026');
        foreach ($expected['differences'] as $d) {
            $preview->assertSee("Keep has {$d['keep']} {$d['symbol']}, the file {$d['file']}.")->assertSee('Line '.$d['line']);
        }
        $preview->assertSee('Keep never changes a lot to match it.')
            ->assertSee('The 4 prices are the same as Keep\'s for that day, so no value changes.', false)
            ->assertSee('LNMG is the symbol since Aug 3, 2026 (it was LNTN)')
            ->assertSee('None: no price in the row')
            ->assertSee('Set the 4 prices');
        $doc = (string) $preview->getContent();
        foreach ($expected['keep_quantities'] as $symbol => $quantity) {
            [$whole, $fraction] = explode('.', $quantity);
            $this->assertStringContainsString('<span class="sym">'.$symbol.'</span>', $doc);
            $this->assertStringContainsString('<span class="qty">'.$whole.'<span class="qf">.'.$fraction.'</span></span>', $doc, $symbol);
        }
        $this->assertSame(1, substr_count($doc, '<span class="flag-mark chip warn">Differs</span>'));

        $this->post(route('plan.investments.prices.import.commit', $token))->assertRedirect(route('plan.investments.prices'));
        $this->get(route('plan.investments.prices'))->assertOk()->assertSee('Read brokerage-positions.csv: no price changed.')->assertSee('One quantity differs from Keep\'s, as the check listed.');

        // It reported; it changed nothing: no activity, no lot, no cash, and no price (the four are the price file's).
        $this->assertSame($activities, DB::table('investment_activities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($lots, DB::table('lots')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($transactions, DB::table('transactions')->count());
        $this->assertSame($prices, DB::table('security_prices')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        foreach ($expected['prices_set'] as $set) {
            $symbol = $set['symbol'] === 'LNMG' ? 'LNTN' : $set['symbol'];
            $this->assertSame($set['price'], (string) DB::table('security_prices')->where('security_id', $this->ids['securities'][$symbol])->where('date', $set['date'])->value('price'));
        }
        $this->assertNotNull(app(PriceFileMappings::class)->remembered('positions', $this->ids['accounts']['brk']));
        $this->assertNull(app(PriceFileMappings::class)->remembered('positions', $this->ids['accounts']['ira']), 'A positions file\'s columns are remembered for its account.');
    }

    public function test_a_positions_file_on_its_own_sets_its_prices(): void
    {
        $upload = $this->post(route('plan.investments.prices.import.upload'), ['kind' => 'positions', 'account' => $this->ids['accounts']['brk'], 'date' => '2026-10-31', 'file' => $this->sample('brokerage-positions.csv')]);
        $token = self::token($upload);
        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'quantity' => 'Quantity', 'price' => 'Price', 'value' => 'Market Value', 'decimal' => '.', 'remember' => '1']);
        $this->get(route('plan.investments.prices.import.preview', $token))->assertOk()->assertSee('4 prices are set for Oct 31, 2026.');
        $this->post(route('plan.investments.prices.import.commit', $token));

        $this->get(route('plan.investments.prices'))->assertSee('From brokerage-positions.csv: added 4 prices.');
        $this->assertSame(4, DB::table('security_prices')->where('source', 'positions_csv')->where('date', '2026-10-31')->count());
        $this->assertSame(0, DB::table('security_prices')->where('security_id', $this->ids['securities']['LNTN'])->count(), 'LNMG\'s row has no price and sets none.');
    }

    /**
     * The open lots at the end of a day, from the stored activity dated on or
     * before it (a transfer's other half with it), by holding.
     *
     * @return array<string, list<Lot>>
     */
    private function openLotsOn(string $date): array
    {
        $lots = app(Lots::class);
        $all = $lots->activities();
        $peers = [];
        foreach ($all as $a) {
            if ($a->date <= $date && $a->peerActivityId !== null) {
                $peers[(int) $a->peerActivityId] = true;
            }
        }

        return $lots->replayer()->run(array_values(array_filter($all, static fn (Activity $a): bool => $a->date <= $date || isset($peers[(int) $a->id]))))->openLots();
    }
}

<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\History\Action;
use App\Invest\ActivityService;
use App\Invest\PriceFiles\PriceFileMappings;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\Security;
use App\Money\Price;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, step 9: Plan › Investments › Prices on a small household made in
 * the test (mockups YM31 to YM34). The empty state; a price by hand, exact to
 * 12 decimal places, one per security per day, changed and removed, each in
 * the security's history; the latest price of each and one security's
 * prices with the month ends that have none; a price file's unreadable rows,
 * repeats, disagreements, replaced prices, decimal commas and symbols matched
 * by their day; a positions file's prices worked out from a value, its
 * unknown symbols, a holding it has no row for, and its never changing a lot.
 * No request leaves Keep. And step 8's carried item: the replay's refusals
 * name the day as the pages do ("Sell on Oct 20, 2026").
 */
class PricesScreensTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    private Account $brokerage;

    private Security $qrtz;

    private Security $eth;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->brokerage = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $securities = app(Securities::class);
        $this->qrtz = $securities->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
        $this->eth = $securities->add('ETH', 'Ether', SecurityType::Crypto, 18);
    }

    private function addPrice(array $fields): TestResponse
    {
        return $this->from(route('plan.investments.prices'))->post(route('plan.investments.prices.store'), $fields);
    }

    /** @return array<string, string> date => price, for a security */
    private function pricesOf(Security $security): array
    {
        return DB::table('security_prices')->where('security_id', $security->id)->orderBy('date')->get()
            ->mapWithKeys(fn ($r): array => [substr((string) $r->date, 0, 10) => (string) $r->price])->all();
    }

    private function upload(string $name, string $content, array $fields = []): TestResponse
    {
        return $this->from(route('plan.investments.prices.import'))->post(route('plan.investments.prices.import.upload'), $fields + ['kind' => 'prices', 'file' => UploadedFile::fake()->createWithContent($name, $content)]);
    }

    private static function token(TestResponse $response): string
    {
        preg_match('~/import/([0-9a-f]{32})/~', (string) $response->headers->get('Location'), $m);

        return $m[1] ?? '';
    }

    public function test_the_empty_state_and_the_tab(): void
    {
        $page = $this->get(route('plan.investments.prices'))->assertOk()
            ->assertSee('No prices yet')
            ->assertSee('Keep never looks prices up on the internet: type one, or import a price file or your broker\'s positions file.', false)
            ->assertSee('Import a price file')->assertSee('Import a positions file')
            ->assertSee('Add a price')->assertSee('Price (up to 12 decimal places)');
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(1, $doc->query('//nav[@aria-label="Plan"]//a[@aria-current="page"][.="Investments"]')->length);
        // Step 11 adds Holdings (first) and Gains, as the mockups' row draws them.
        $this->assertSame(['Holdings', 'Activity', 'Securities', 'Gains', 'Prices'], array_map(fn ($a) => trim($a->textContent), iterator_to_array($doc->query('//nav[@aria-label="Investments"]//a'))));
        $this->assertSame(1, $doc->query('//nav[@aria-label="Investments"]//a[@aria-current="page"][.="Prices"]')->length);
        $this->assertSame(1, $doc->query('//footer[@class="advice-foot"]')->length, 'the "not advice" line');
        $this->assertSame(1, $doc->query('//select[@name="security"]/option[.="Choose a security or coin"]')->length);
    }

    public function test_a_price_by_hand_is_exact_one_a_day_changed_and_removed(): void
    {
        // Up to 12 decimal places, exact: ETH at $2,712.987654321.
        $this->addPrice(['security' => $this->eth->id, 'date' => '2026-10-31', 'price' => '2,712.987654321'])
            ->assertRedirect(route('plan.investments.prices', ['security' => $this->eth->id]));
        $this->assertSame(['2026-10-31' => '2712.987654321000'], $this->pricesOf($this->eth));
        $this->get(route('plan.investments.prices', ['security' => $this->eth->id]))->assertSee('Added $2,712.987654321 for ETH on Oct 31, 2026.');
        $this->addPrice(['security' => $this->qrtz->id, 'date' => '2026-09-30', 'price' => '$0.000001234567'])->assertRedirect();
        $this->assertSame(['2026-09-30' => '0.000001234567'], $this->pricesOf($this->qrtz));

        // Thirteen places, a word, a minus, no day, no security: each refused under its own field.
        foreach ([
            ['price' => '1.0000000000001', 'error' => 'has more than 12 decimal places.', 'field' => 'price'],
            ['price' => 'lots', 'error' => 'is not a price.', 'field' => 'price'],
            ['price' => '-3', 'error' => 'is not a price.', 'field' => 'price'],
            ['price' => '', 'error' => 'Enter the price, such as 28.62.', 'field' => 'price'],
        ] as $case) {
            $this->addPrice(['security' => $this->qrtz->id, 'date' => '2026-10-01', 'price' => $case['price']])->assertSessionHasErrors([$case['field']]);
            $this->assertStringContainsString($case['error'], session('errors')->first($case['field']));
        }
        $this->addPrice(['security' => '', 'date' => '', 'price' => '5'])->assertSessionHasErrors(['security', 'date']);
        $this->assertSame(['2026-09-30' => '0.000001234567'], $this->pricesOf($this->qrtz), 'Nothing refused was kept.');

        // One price per security per day: a second for Sep 30 is refused under the date.
        $this->addPrice(['security' => $this->qrtz->id, 'date' => '2026-09-30', 'price' => '61.85'])->assertSessionHasErrors(['date']);
        $this->assertSame('QRTZ already has a price on Sep 30, 2026, $0.000001234567. A security has one price a day: change that one instead.', session('errors')->first('date'));
        $this->get(route('plan.investments.prices'))->assertOk()->assertSee('value="61.85"', false); // what was typed, shown again (ErrorsTiedToFieldsTest checks the error under the date)

        // Change it: the price, then the day; to a day that has one is refused.
        $id = (int) DB::table('security_prices')->where('security_id', $this->qrtz->id)->value('id');
        $this->get(route('plan.investments.prices.edit', $id))->assertOk()->assertSee('Price of QRTZ on Sep 30, 2026')->assertSee('value="0.000001234567"', false)->assertSee('By hand');
        $this->from(route('plan.investments.prices.edit', $id))->put(route('plan.investments.prices.update', $id), ['date' => '2026-09-30', 'price' => '61.85'])->assertRedirect();
        $this->from(route('plan.investments.prices.edit', $id))->put(route('plan.investments.prices.update', $id), ['date' => '2026-10-02', 'price' => '61.85'])->assertRedirect();
        $this->assertSame(['2026-10-02' => '61.850000000000'], $this->pricesOf($this->qrtz));
        app(Prices::class)->add($this->qrtz->id, '2026-10-03', Price::of('62'));
        $this->from(route('plan.investments.prices.edit', $id))->put(route('plan.investments.prices.update', $id), ['date' => '2026-10-03', 'price' => '61.85'])->assertSessionHasErrors(['date']);

        // Remove it.
        $this->from(route('plan.investments.prices.edit', $id))->delete(route('plan.investments.prices.destroy', $id))->assertRedirect(route('plan.investments.prices', ['security' => $this->qrtz->id]));
        $this->assertSame(['2026-10-03' => '62.000000000000'], $this->pricesOf($this->qrtz));
        $this->get(route('plan.investments.prices.edit', $id))->assertNotFound();

        // Each in the security's history, shown on its edit page.
        $actions = HistoryEntry::query()->where('subject_type', 'security')->where('subject_id', $this->qrtz->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame([Action::SECURITY_ADDED, Action::PRICE_ADDED, Action::PRICE_CHANGED, Action::PRICE_CHANGED, Action::PRICE_ADDED, Action::PRICE_REMOVED], $actions);
        $this->get(route('plan.investments.securities.edit', $this->qrtz))->assertOk()
            ->assertSee('Price typed by hand: $0.000001234567 on Sep 30, 2026.')
            ->assertSee('Price changed by hand: $61.85 on Oct 2, 2026 (it was $61.85 on Sep 30, 2026).')
            ->assertSee('Price removed: $61.85 on Oct 2, 2026.');

        // A security with prices can't be deleted (step 8's rule still holds).
        $this->expectException(KeepException::class);
        app(Securities::class)->delete($this->qrtz);
    }

    public function test_the_latest_of_each_and_a_history_with_its_missing_month_end(): void
    {
        $prices = app(Prices::class);
        foreach (['2026-01-31' => '57.40', '2026-02-28' => '58.10', '2026-04-30' => '58.90', '2026-04-15' => '58.50'] as $day => $price) {
            $prices->add($this->qrtz->id, $day, Price::of($price));
        }

        $page = $this->get(route('plan.investments.prices', ['security' => $this->qrtz->id]))->assertOk()
            ->assertSeeInOrder(['ETH', 'No price', 'Never priced: valued at cost', 'QRTZ', '$58.90', 'Apr 30, 2026', 'By hand'])
            ->assertSeeInOrder(['Jan 31, 2026', '$57.40', 'Feb 28, 2026', '$58.10', 'Mar 31, 2026', 'None', 'Values on this day use Feb 28', 'Apr 15, 2026', '$58.50', 'Apr 30, 2026', '$58.90']);
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(1, $doc->query('//table[contains(@class,"price-table")]//tr[contains(@class,"is-flagged")]/th[.="Mar 31, 2026"]')->length, 'March 31 is flagged: no price that month.');
        $this->assertSame(4, $doc->query('//a[starts-with(.,"Change")]')->length);

        // The history's security is chosen with a GET form; one never priced says so.
        $this->get(route('plan.investments.prices', ['security' => $this->eth->id]))->assertOk()->assertSee('ETH has no price yet: it is valued at what it cost.');
        // The latest price on or before a day, from what is stored (what a holding is valued at).
        $this->assertSame(['2026-02-28', '58.100000000000'], [$prices->history()->on($this->qrtz->id, '2026-03-31')['date'], $prices->history()->on($this->qrtz->id, '2026-03-31')['price']->toPlainString()]);
    }

    public function test_a_price_files_unreadable_rows_repeats_disagreements_and_replaced_prices(): void
    {
        app(Prices::class)->add($this->qrtz->id, '2026-09-30', Price::of('61.00'));
        $csv = implode("\n", [
            'Day;Ticker;Close',
            '30.09.2026;qrtz;61,85',          // 2: replaces $61.00 (decimal comma, symbol in small letters)
            '31.10.2026;QRTZ;62,30',          // 3: added
            '31.10.2026;QRTZ;62,30',          // 4: a repeat of line 3
            '31.10.2026;ETH;2712,1',          // 5: two prices for ETH on Oct 31...
            '31.10.2026;ETH;2712,2',          // 6: ...so neither is used
            '31.13.2026;QRTZ;1',              // 7: not a real date
            ';QRTZ;1',                        // 8: no date
            '01.10.2026;;1',                  // 9: no symbol
            '02.10.2026;QRTZ;',               // 10: no price
            '03.10.2026;QRTZ;abc',            // 11: not a number
            '04.10.2026;QRTZ;-1',             // 12: below zero
            '05.10.2026;QRTZ;1,0000000000001', // 13: thirteen places
            '06.10.2026;ZZZQ;1',              // 14: unknown
        ])."\n";

        $upload = $this->upload('mixed.csv', $csv);
        $token = self::token($upload);
        $upload->assertRedirect(route('plan.investments.prices.import.columns', $token));
        $this->get(route('plan.investments.prices.import.columns', $token))->assertOk()->assertSee('A comma, like 1.234,56');
        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Ticker', 'date' => 'Day', 'format' => 'DD/MM/YYYY', 'price' => 'Close', 'decimal' => ',', 'remember' => '0'])->assertRedirect();

        $preview = $this->get(route('plan.investments.prices.import.preview', $token))->assertOk()
            ->assertSee('<strong>1</strong> price to add', false)
            ->assertSee('<strong>1</strong> to replace a different price', false)
            ->assertSee('<strong>1</strong> unknown symbol, skipped', false)
            ->assertSee('<strong>10</strong> rows skipped for another reason', false)
            ->assertSee('Replaces $61.00 (by hand)')
            ->assertSee('The same as line 3: skipped.')
            ->assertSee('Lines 5 and 6 give ETH different prices on Oct 31, 2026: none of them is used.')
            ->assertSee('The date 31.13.2026 is not a real date.')
            ->assertSee('There is no date.')->assertSee('There is no symbol.')->assertSee('There is no price.')
            ->assertSee('"abc" is not a number.')
            ->assertSee('"-1" is below zero. A price is zero or more.')
            ->assertSee('has more than 12 decimal places.')
            ->assertSee('Add 1 price and replace 1');

        $this->post(route('plan.investments.prices.import.commit', $token))->assertRedirect(route('plan.investments.prices'));
        $this->assertSame(['2026-09-30' => '61.850000000000', '2026-10-31' => '62.300000000000'], $this->pricesOf($this->qrtz));
        $this->assertSame([], $this->pricesOf($this->eth));
        $this->assertSame(['price_csv'], DB::table('security_prices')->distinct()->pluck('source')->all(), 'A replaced price says where it came from now.');
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::PRICES_IMPORTED)->where('subject_id', $this->qrtz->id)->count());
        $this->get(route('plan.investments.securities.edit', $this->qrtz))->assertSee('Prices from mixed.csv, a price file: 1 added, 1 replaced (Sep 30, 2026 to Oct 31, 2026).');
        $this->assertNull(app(PriceFileMappings::class)->remembered('prices', null), 'Not remembered when the tick is off.');
    }

    public function test_a_price_file_matches_a_symbol_by_its_day(): void
    {
        $service = app(ActivityService::class);
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $this->qrtz->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'symbol_change', 'date' => '2026-08-03', 'security_id' => $this->qrtz->id, 'new_symbol' => 'QZS', 'new_name' => 'Quartz Systems']);
        $this->assertSame('QZS', $this->qrtz->fresh()->symbol);

        $token = self::token($this->upload('renamed.csv', "Date,Symbol,Price\n2026-07-31,QRTZ,60.75\n2026-08-31,QZS,61.10\n2026-08-31,QRTZ,9.99\n2026-07-31,QZS,1.00\n"));
        $this->get(route('plan.investments.prices.import.preview', $token))->assertRedirect(route('plan.investments.prices.import.columns', $token));
        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'date' => 'Date', 'format' => 'YYYY-MM-DD', 'price' => 'Price', 'remember' => '1']);
        $this->get(route('plan.investments.prices.import.preview', $token))->assertOk()
            ->assertSee('QRTZ isn\'t a security\'s symbol in Keep on Aug 31, 2026, only on other days: skipped.')
            ->assertSee('QRTZ is a symbol in Keep, but not on the day of line 4.')
            ->assertSee('QZS is a symbol in Keep, but not on the day of line 5.')
            ->assertSee('<strong>2</strong> unknown symbols, skipped', false)
            ->assertDontSee('isn\'t a security in Keep.', false);
        $this->post(route('plan.investments.prices.import.commit', $token));
        $this->assertSame(['2026-07-31' => '60.750000000000', '2026-08-31' => '61.100000000000'], $this->pricesOf($this->qrtz));
    }

    public function test_a_positions_file_works_a_price_out_from_a_value_and_lists_what_it_lacks(): void
    {
        $service = app(ActivityService::class);
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $this->qrtz->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $this->eth->id, 'quantity' => '1.5', 'acquired_on' => '2024-06-03', 'basis_minor' => 300000]);
        // A sale after the file's day: Keep's quantity is the one at the end of that day.
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'sell', 'date' => '2026-10-20', 'security_id' => $this->qrtz->id, 'quantity' => '10', 'amount_minor' => 60000, 'fee_minor' => 0]);
        $activities = DB::table('investment_activities')->count();
        $lots = DB::table('lots')->get()->map(fn ($r) => (array) $r)->all();

        $csv = "Symbol,Shares,Market Value\nQRTZ,40,2460.00\nZZZQ,3,30\nQRTZ2,,\n";
        $upload = $this->upload('positions.csv', $csv, ['kind' => 'positions', 'account' => $this->brokerage->id, 'date' => '2026-10-15']);
        $token = self::token($upload);
        $html = (string) $this->get(route('plan.investments.prices.import.columns', $token))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<select id="map-quantity" name="quantity"[^>]*>.*?<option value="Shares" selected~s', $html);
        $this->assertMatchesRegularExpression('~<select id="map-value" name="value"[^>]*>.*?<option value="Market Value" selected~s', $html);

        // Neither a price nor a value column: refused under the price column.
        $this->from(route('plan.investments.prices.import.columns', $token))->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'quantity' => 'Shares', 'price' => '', 'value' => ''])
            ->assertSessionHasErrors(['price' => 'Choose the price column, the value column, or both.']);
        $this->post(route('plan.investments.prices.import.columns.store', $token), ['symbol' => 'Symbol', 'quantity' => 'Shares', 'value' => 'Market Value', 'remember' => '1'])->assertRedirect();

        $this->get(route('plan.investments.prices.import.preview', $token))->assertOk()
            ->assertSee('$61.50')->assertSee('The value ÷ the quantity')
            ->assertSee('Keep has 1.500000000000000000 ETH; the file has no row for it.')
            ->assertSee('ZZZQ isn&#039;t a security in Keep on Oct 15, 2026: its quantity isn&#039;t checked and its price is skipped.', false)
            ->assertSee('There is no quantity.')
            ->assertSee('Set the price');
        $this->post(route('plan.investments.prices.import.commit', $token))->assertRedirect(route('plan.investments.prices'));
        $this->assertSame(['2026-10-15' => '61.500000000000'], $this->pricesOf($this->qrtz));
        $this->assertSame('positions_csv', DB::table('security_prices')->value('source'));
        $this->get(route('plan.investments.prices'))->assertSee('One quantity differs from Keep&#039;s, as the check listed.', false);

        // A second file for the same day: a different price replaces the first one's, and 30 QRTZ differs from the 40 Keep has that day (the sale is on Oct 20).
        $again = $this->upload('positions.csv', "Symbol,Shares,Market Value\nQRTZ,30,1860.00\nETH,1.5,4500\n", ['kind' => 'positions', 'account' => $this->brokerage->id, 'date' => '2026-10-15']);
        $this->get(route('plan.investments.prices.import.columns', self::token($again)))->assertOk();
        $this->post(route('plan.investments.prices.import.columns.store', self::token($again)), ['symbol' => 'Symbol', 'quantity' => 'Shares', 'value' => 'Market Value']);
        $this->get(route('plan.investments.prices.import.preview', self::token($again)))->assertOk()
            ->assertSee('Keep has 40.000000 QRTZ, the file 30.')->assertSee('Replaces $61.50');

        $this->assertSame($activities, DB::table('investment_activities')->count(), 'A positions file never adds or changes an activity.');
        $this->assertSame($lots, DB::table('lots')->get()->map(fn ($r) => (array) $r)->all(), 'Nor a lot.');
    }

    public function test_the_import_refuses_what_it_cant_take_under_its_fields(): void
    {
        $this->from(route('plan.investments.prices.import'))->post(route('plan.investments.prices.import.upload'), ['kind' => 'positions', 'account' => '', 'date' => ''])
            ->assertSessionHasErrors(['file', 'account', 'date']);
        $checking = $this->account('Everyday Checking');
        $this->upload('p.csv', "Symbol,Quantity,Price\nQRTZ,1,2\n", ['kind' => 'positions', 'account' => $checking->id, 'date' => '2026-10-15'])->assertSessionHasErrors(['account']);
        $this->upload('empty.csv', '')->assertSessionHasErrors(['file']);
        $this->upload('statement.ofx', "OFXHEADER:100\n<OFX></OFX>")->assertSessionHasErrors(['file']);

        // Someone else's waiting file, or one that is gone, is not found.
        $this->get(route('plan.investments.prices.import.preview', str_repeat('a', 32)))->assertNotFound();
        $token = self::token($this->upload('p.csv', "Date,Symbol,Price\n2026-10-15,QRTZ,1\n"));
        $this->delete(route('plan.investments.prices.import.cancel', $token))->assertRedirect(route('plan.investments.prices'));
        $this->get(route('plan.investments.prices.import.preview', $token))->assertNotFound();
        $this->assertSame(0, DB::table('security_prices')->count());
    }

    public function test_the_replays_refusals_name_the_day_as_the_pages_do(): void
    {
        $service = app(ActivityService::class);
        $buy = $service->add(['account_id' => $this->brokerage->id, 'kind' => 'buy', 'date' => '2026-10-01', 'security_id' => $this->qrtz->id, 'quantity' => '10', 'amount_minor' => 60000, 'fee_minor' => 0]);
        $service->add(['account_id' => $this->brokerage->id, 'kind' => 'sell', 'date' => '2026-10-20', 'security_id' => $this->qrtz->id, 'quantity' => '10', 'amount_minor' => 62000, 'fee_minor' => 0]);

        // Removing the buy would leave the sale with nothing to sell: refused, with the day as the pages write it.
        try {
            $service->remove($buy);
            $this->fail('Removing the buy should be refused.');
        } catch (KeepException $e) {
            $this->assertStringStartsWith('Sell on Oct 20, 2026: ', $e->getMessage());
            $this->assertStringNotContainsString('2026-10-20', $e->getMessage());
        }
        $this->get(route('plan.investments.activity.delete', $buy))->assertOk()->assertSee('Sell on Oct 20, 2026: ')->assertDontSee('2026-10-20: ');
    }
}

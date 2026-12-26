<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Invest\ActivityService;
use App\Invest\Gains;
use App\Invest\Holdings;
use App\Invest\Lots;
use App\Invest\PriceFiles\PositionsChecks;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SymbolsOnDays;
use App\Invest\Term;
use App\Models\Security;
use App\Money\Money;
use App\Money\Price;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 11, against the fixture (tests/Support/HouseholdInvest),
 * without changing it or expected.json: every figure the Holdings and Gains
 * pages show comes from App\Invest\Holdings and App\Invest\Gains, which only
 * call the replay (Lots), HoldingValue, UnrealizedTotal and the stored prices,
 * and is checked here against expected.json:
 *
 * - each holding at each of the 12 month ends (quantity, price, its day, old or
 *   not, value, open basis, label), each account's holdings value, and
 *   October 31, 2026's holdings, accounts and total ($27,154.53, $23,428.59,
 *   +$3,725.94, 15.9%), through the class and through the pages;
 * - every sale piece (13, in order), the summaries for 2025 and 2026 (pieces,
 *   proceeds, basis, gain; the basis-missing and tax-advantaged pieces left
 *   out and counted), the received coin;
 * - with the household under it: each account's cash and account value on
 *   October 31 and the allocation ($60,405.38, of which $33,250.85 cash).
 */
class HoldingsAndGainsFixtureTest extends TestCase
{
    use BuildsThePlan;
    use ParsesHtml;
    use RunsOnEngines;

    /** @var array{accounts: array<string, int>, securities: array<string, int>, activities: array<string, int>} */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00', 'UTC'));
    }

    /** The fixture's activity as rows, the lots worked out, and its price file stored by hand (ZZZQ skipped). */
    private function bare(): void
    {
        $this->ids = InvestFixture::insert();
        app(Lots::class)->rebuild();
        self::storePrices();
    }

    private static function storePrices(): void
    {
        $symbols = new SymbolsOnDays;
        $prices = app(Prices::class);
        $stored = 0;
        foreach (InvestFixture::priceRows() as [$date, $symbol, $price]) {
            $id = $symbols->find($symbol, $date);
            if ($id !== null) {
                $prices->add($id, $date, Price::of($price));
                $stored++;
            }
        }
        self::assertSame(95, $stored);
    }

    public function test_each_holding_at_each_month_end_and_october_31_are_the_fixtures(): void
    {
        $this->bare();
        $expected = InvestFixture::expected();
        $accountKey = array_flip($this->ids['accounts']);
        $securityKey = array_flip($this->ids['securities']);
        $holdings = app(Holdings::class);
        $checked = 0;

        foreach ($expected['month_ends'] as $end) {
            $on = $holdings->on($end['date']);
            $found = [];
            foreach ($on['accounts'] as $row) {
                $key = $accountKey[$row['account']->id];
                foreach ($row['holdings'] as $h) {
                    $v = $h['value'];
                    $found[$key][$securityKey[$h['security_id']]] = [$h['symbol'], $v->quantity->toPlainString(), $v->price?->toPlainString(), $v->priceDate, $v->oldPrice, $v->value->minor(), $v->basisOpen?->minor(), $v->label];
                }
                $this->assertSame($end['accounts'][$key]['holdings_value'] ?? 0, $row['value']->minor(), "{$key}'s holdings value on {$end['date']}.");
            }

            foreach ($end['accounts'] as $key => $figures) {
                $want = [];
                foreach ($figures['holdings'] as $symbol => $h) {
                    $want[$symbol] = [$h['shown_as'], $h['quantity'], $h['price'], $h['price_date'], $h['old_price'], $h['value'], $h['basis_open'], $h['label']];
                    $checked++;
                }
                ksort($want);
                $got = $found[$key] ?? [];
                ksort($got);
                $this->assertSame($want, $got, "{$key} on {$end['date']}.");
            }
        }
        $this->assertGreaterThan(80, $checked);

        // October 31, 2026: each holding, each account and every account.
        $u = $expected['unrealized'];
        $on = $holdings->on($u['date']);
        foreach ($on['accounts'] as $row) {
            $key = $accountKey[$row['account']->id];
            $t = $row['total'];
            $this->assertSame(array_values($u['accounts'][$key]), [$t->value->minor(), $t->basisOpen->minor(), $t->gain->minor(), $t->gainPercent], "{$key} on Oct 31.");
            $this->assertSame($u['accounts'][$key]['value'], $row['value']->minor());
            foreach ($row['holdings'] as $h) {
                $want = array_values(array_filter($u['holdings'], fn (array $x): bool => $x['account'] === $key && $x['symbol'] === $securityKey[$h['security_id']]))[0];
                $v = $h['value'];
                $this->assertSame([$want['value'], $want['basis_open'], $want['gain'], $want['gain_percent'], $want['label']], [$v->value->minor(), $v->basisOpen?->minor(), $v->gain?->minor(), $v->gainPercent, $v->label]);
            }
        }
        $this->assertSame([2715453, 2342859, 372594, '15.9'], [$on['value']->minor(), $on['total']->basisOpen->minor(), $on['total']->gain->minor(), $on['total']->gainPercent]);
        $this->assertSame(array_values($u['total']), [$on['total']->value->minor(), $on['total']->basisOpen->minor(), $on['total']->gain->minor(), $on['total']->gainPercent]);

        // The page, as the mockup draws it (YM1): the figures, the never-priced holding, the total.
        $this->get(route('plan.investments', ['date' => '2026-10-31']))->assertOk()
            ->assertSee('Holdings by account')->assertSee('Value on Oct 31')
            ->assertSeeInOrder(['HLI', '$28.62', 'On Oct 31', '$881.23', '$790.54', '+$90.69', '11.5%'], false)
            ->assertSeeInOrder(['LNMG', 'No price', 'At cost: never priced', '$410.00', 'At cost', '$410.00', '$0.00', '—'], false)
            ->assertSeeInOrder(['Holdings in Harborview Brokerage', '$7,420.83', '$6,498.94', '+$921.89', '14.2%'], false)
            ->assertSeeInOrder(['Holdings in Retirement IRA', '$1,803.00', '$1,624.00', '+$179.00', '11.0%'], false)
            ->assertSeeInOrder(['Holdings in Coin exchange', '$7,175.60', '$6,182.75', '+$992.85', '16.1%'], false)
            ->assertSeeInOrder(['Holdings in Hardware wallet', '$8,751.05', '$7,122.90', '+$1,628.15', '22.9%'], false)
            ->assertSeeInOrder(['Holdings in Health savings (HSA)', '$2,004.05', '$2,000.00', '+$4.05', '0.2%'], false)
            ->assertSeeInOrder(["All investment accounts' holdings", '$27,154.53', '$23,428.59', '+$3,725.94', '15.9%'], false)
            ->assertSee('Lantern Mills Group (LNMG) has never been priced.', false)
            ->assertSee('are valued at their cost, $410.00, and labelled "at cost": gain $0.00, no percent.', false)
            ->assertSee('Keep records what you enter and does the arithmetic. It is not tax or investment advice.');

        // An old price (YM4): QRTZ on March 31, 2026 at February 28's $58.10.
        $this->get(route('plan.investments', ['date' => '2026-03-31', 'account' => $this->ids['accounts']['brk']]))->assertOk()
            ->assertSee("QRTZ's latest price is from Feb 28, 2026. Valued at $58.10 each, $3,195.50.", false)
            ->assertSeeInOrder(['QRTZ', '$58.10', 'Price from Feb 28', '$3,195.50', '$2,755.00', '+$440.50', '16.0%'], false)
            ->assertSeeInOrder(['Holdings in Harborview Brokerage', '$11,452.50', '$10,545.23', '+$907.27', '8.6%'], false)
            ->assertDontSee("All investment accounts' holdings");

        // A basis missing (YM3): OBCO on January 31, 2026, its value counted, left out of the basis and gain.
        $this->get(route('plan.investments', ['date' => '2026-01-31', 'account' => $this->ids['accounts']['brk']]))->assertOk()
            ->assertSee('OBCO in Harborview Brokerage has no basis', false)
            ->assertSeeInOrder(['OBCO', '$11.90', 'On Jan 31', '$595.00', 'Basis missing', 'Not worked out', '—'], false)
            ->assertSeeInOrder(['Holdings in Harborview Brokerage', 'OBCO: basis missing, left out of the basis and gain', '$11,921.66', '$10,526.03', '+$800.63', '7.6%'], false);

        // Gains › Unrealized shows the same table.
        $this->get(route('plan.investments.gains.unrealized', ['date' => '2026-10-31']))->assertOk()
            ->assertSee('Unrealized gains and losses')
            ->assertSeeInOrder(["All investment accounts' holdings", '$27,154.53', '$23,428.59', '+$3,725.94', '15.9%'], false);
    }

    public function test_the_sale_pieces_the_summaries_and_the_received_coin_are_the_fixtures(): void
    {
        $this->bare();
        $expected = InvestFixture::expected();
        $activityKey = array_flip($this->ids['activities']);
        $accountKey = array_flip($this->ids['accounts']);
        $securityKey = array_flip($this->ids['securities']);
        $gains = app(Gains::class);

        $rows = $gains->pieces();
        $this->assertCount(13, $rows);
        $this->assertSame(10, Gains::saleCount($rows));
        $this->assertSame(
            array_map(static fn (array $p): array => [$p['sale'], $p['what'], $p['account'], $p['symbol'], $p['origin'], $p['quantity'], $p['acquired'], $p['sold'], $p['proceeds'], $p['basis'], $p['gain'], $p['term'], $p['basis_missing'], $p['tax_advantaged']], $expected['sale_pieces']),
            array_map(static fn (array $r): array => [
                $activityKey[(int) $r['piece']->saleActivityId], $r['what'], $accountKey[$r['account']->id], $securityKey[(int) $r['piece']->securityId], $activityKey[(int) $r['piece']->originActivityId],
                $r['piece']->quantity->toPlainString(), $r['piece']->acquiredOn, $r['piece']->soldOn, $r['piece']->proceeds->minor(), $r['piece']->basis?->minor(), $r['piece']->gain()?->minor(), $r['piece']->term->value, $r['basis_missing'], $r['tax_advantaged'],
            ], $rows),
        );

        // The filters: a year, an account, a term.
        $this->assertCount(2, $gains->pieces('2025'));
        $this->assertCount(11, $gains->pieces('2026'));
        $this->assertCount(1, $gains->pieces(null, $this->ids['accounts']['ira']));
        $this->assertSame(['long', 'long', 'long', 'long', 'long'], array_map(static fn (array $r): string => $r['piece']->term->value, $gains->pieces(null, null, Term::Long)));

        foreach (['2025', '2026'] as $year) {
            $want = $expected['summaries'][$year];
            $got = $gains->summary($year);
            foreach (['short', 'long'] as $term) {
                $this->assertSame($want[$term], ['proceeds' => $got[$term]['proceeds']->minor(), 'basis' => $got[$term]['basis']->minor(), 'gain' => $got[$term]['gain']->minor(), 'pieces' => $got[$term]['pieces']], "{$year} {$term}.");
            }
            $this->assertSame([$want['left_out_basis_missing'], $want['left_out_tax_advantaged']], [count($got['basis_missing']), count($got['tax_advantaged'])]);
            $this->assertSame($want['received_listed_apart'], array_map(fn (array $r): array => [
                'activity' => $activityKey[$r['id']], 'account' => $accountKey[$r['account']->id], 'symbol' => $r['symbol'], 'date' => $r['date'], 'quantity' => $r['quantity']->toPlainString(), 'value' => $r['value']->minor(), 'memo' => $r['what'],
            ], $got['received']));
        }
        $this->assertSame([$expected['headline']['summary_2026']['short'], $expected['headline']['summary_2026']['long']], [$expected['summaries']['2026']['short'], $expected['summaries']['2026']['long']]);

        // Received coins.
        $received = $gains->received();
        $this->assertSame(array_map(static fn (array $r): array => [$r['date'], $r['symbol'], $r['quantity'], $r['value']], $expected['received']), array_map(static fn (array $r): array => [$r['date'], $r['symbol'], $r['quantity']->toPlainString(), $r['value']->minor()], $received));

        // The pages (YM35, YM37, YM38).
        $this->get(route('plan.investments.gains'))->assertOk()
            ->assertSee('Keep does not adjust for wash sales or other rules that can change a gain.', false)
            ->assertSee('13 pieces from 10 sales, trades and fees.')
            ->assertSeeInOrder(['HLI', 'Harborview Brokerage', '120', 'Mar 12, 2024', 'Aug 14, 2026', '$3,253.43', '$2,715.30', '+$538.13', 'Long'], false)
            ->assertSeeInOrder(['HLI', 'Harborview Brokerage', '10', 'Nov 18, 2025', 'Aug 14, 2026', '$271.12', '$257.11', '+$14.01', 'Short'], false)
            ->assertSee('Network fee on the Aug 20 transfer')->assertSee('Traded for ETH')
            ->assertSee("Basis missing: left out of the summary's totals, counted", false)->assertSee('Tax-advantaged: left out of the summary');
        $this->get(route('plan.investments.gains', ['year' => '2026', 'account' => $this->ids['accounts']['brk'], 'term' => 'long']))->assertOk()
            ->assertSee('4 pieces from 4 sales, trades and fees.');
        $this->get(route('plan.investments.gains.summary', ['year' => '2026']))->assertOk()
            ->assertSee('Not a tax form', false)
            ->assertSeeInOrder(['Short term', '6', '$2,984.16', '$2,963.60', '+$20.56', 'Long term', '3', '$6,694.68', '$5,850.83', '+$843.85'], false)
            ->assertSee('1 piece with its basis missing: OBCO, sold Feb 10, net proceeds $596.05.', false)
            ->assertSee('1 piece in a tax-advantaged account: TGTM in Retirement IRA, sold Jul 9.', false)
            ->assertSee('0.001234567890123456 ETH received Jul 31, 2026 in Coin exchange (staking reward; value when received), valued at $3.21 when received.', false);
        $this->get(route('plan.investments.gains.summary', ['year' => '2025']))->assertOk()
            ->assertSeeInOrder(['Short term', '1', '$870.62', '$906.97', '−$36.35', 'Long term', '1', '$279.55', '$236.15', '+$43.40'], false)
            ->assertSee('Nothing sold in 2025 is left out.');
        $this->get(route('plan.investments.gains.received'))->assertOk()
            ->assertSeeInOrder(['Jul 31, 2026', 'Coin exchange', 'ETH', '0', '.001234567890123456', '$3.21', 'staking reward'], false);

        // The five are links in a panel of each page (not a third row under the tabs), the page itself marked.
        $views = ['plan.investments.gains' => 'Realized', 'plan.investments.gains.unrealized' => 'Unrealized', 'plan.investments.gains.summary' => 'Summary for a tax year', 'plan.investments.gains.received' => 'Received coins', 'plan.investments.gains.how' => 'How Keep works out gains'];
        foreach ($views as $name => $label) {
            $x = $this->xpath($this->htmlDocument($this->get(route($name))->assertOk()->getContent()));
            $nav = $x->query('//section[contains(@class, "panel")]//nav[@aria-label="Gains"]');
            $this->assertSame(1, $nav->length, $label);
            $links = iterator_to_array($x->query('.//a', $nav->item(0)));
            $this->assertSame(array_values($views), array_map(static fn ($a): string => trim($a->textContent), $links), $label);
            $this->assertSame(array_map(static fn (string $n): string => route($n), array_keys($views)), array_map(static fn ($a): string => $a->getAttribute('href'), $links), $label);
            $this->assertSame([$label], array_map(static fn ($a): string => trim($a->textContent), iterator_to_array($x->query('.//a[@aria-current="page"]', $nav->item(0)))));
            $this->assertSame(2, $x->query('//nav[contains(@class, "subnav")]')->length, "{$label}: Plan's tabs and the investment tabs, no third row");
        }

        // The CSV: one row per piece, formula-safe, amounts as numbers.
        $csv = $this->get(route('plan.investments.gains.export', ['year' => '2026', 'summary' => 1]))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $lines = explode("\r\n", trim(substr((string) $csv->getContent(), 3)));
        $this->assertSame('Security,Account,What,Quantity,Acquired,Sold,Net proceeds,Basis,Gain or loss,Term,Note', $lines[0]);
        $this->assertCount(1 + 9, $lines);
        $this->assertContains('HLI,Harborview Brokerage,sale,120.000000,2024-03-12,2026-08-14,3253.43,2715.30,538.13,Long,', $lines);
        $all = $this->get(route('plan.investments.gains.export'))->assertOk()->getContent();
        $this->assertStringContainsString('OBCO,Harborview Brokerage,sale,50.000000,2024-09-09,2026-02-10,596.05,,,Long,"Basis missing: left out of the summary\'s totals, counted"', (string) $all);
    }

    public function test_each_accounts_cash_and_value_and_the_allocation_with_the_household_under_it(): void
    {
        $this->buildThePlan();
        $invest = InvestFixture::invest();
        $accounts = ['hsa' => $this->accounts['hsa']->id];
        foreach ($invest['new_accounts'] as $a) {
            $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
        }
        foreach ($invest['changed_accounts'] as $a) {
            app(AccountService::class)->update($this->accounts[$a['key']]->refresh(), ['kind' => AccountKind::from($a['kind']), 'tax_advantaged' => $a['tax_advantaged']]);
        }
        $ids = ['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)];
        InvestFixture::addThroughKeep($ids);
        self::storePrices();
        $accountKey = array_flip($accounts);
        $expected = InvestFixture::expected();
        $end = array_values(array_filter($expected['month_ends'], static fn (array $e): bool => $e['date'] === '2026-10-31'))[0];

        $on = app(Holdings::class)->on('2026-10-31');
        $this->assertCount(5, $on['accounts']);
        $cash = 0;
        foreach ($on['accounts'] as $row) {
            $key = $accountKey[$row['account']->id];
            $this->assertSame($end['accounts'][$key]['cash'], $row['cash']->minor(), "{$key}'s cash.");
            $this->assertSame($end['accounts'][$key]['cash'] + $end['accounts'][$key]['holdings_value'], $row['account_value']->minor(), "{$key}'s account value.");
            $cash += $row['cash']->minor();
        }
        $this->assertSame(3325085, $cash);

        $allocation = Holdings::allocation($on);
        $this->assertSame(6040538, $allocation['total']->minor());
        $this->assertSame(
            [['Stocks', 497093, '8.2'], ['Funds, with exchange-traded funds', 625695, '10.4'], ['Bonds', 0, '0.0'], ['Crypto', 1592665, '26.4'], ['Cash in the investment accounts', 3325085, '55.0']],
            array_map(static fn (array $r): array => [$r['label'], $r['value']->minor(), $r['percent']], $allocation['rows']),
        );

        $this->get(route('plan.investments', ['date' => '2026-10-31']))->assertOk()
            ->assertSee('Brokerage, cash $18,844.90, account value $26,265.73', false)
            ->assertSee('Retirement, tax-advantaged, cash $6,444.50, account value $8,247.50', false)
            ->assertSee('Crypto wallet, cash $0.00, account value $8,751.05', false);
        $this->get(route('plan.investments.gains.unrealized', ['date' => '2026-10-31']))->assertOk()
            ->assertSee('On Oct 31, 2026 the investment accounts held $60,405.38: stocks 8.2%, funds 10.4%, crypto 26.4% and cash in the investment accounts 55.0%.', false)
            ->assertSeeInOrder(['Stocks', '$4,970.93', '8.2%', 'Funds, with exchange-traded funds', '$6,256.95', '10.4%', 'Bonds', '$0.00', '0.0%', 'Crypto', '$15,926.65', '26.4%', 'Cash in the investment accounts', '$33,250.85', '55.0%', 'The investment accounts', '$60,405.38', '100.0%'], false);
    }

    public function test_the_last_positions_files_difference_is_worked_out_again_on_holdings(): void
    {
        $this->bare();
        $expected = InvestFixture::expected()['imports']['positions'];
        $brk = $this->ids['accounts']['brk'];
        $upload = $this->post(route('plan.investments.prices.import.upload'), ['kind' => 'positions', 'account' => $brk, 'date' => $expected['as_of'], 'file' => UploadedFile::fake()->createWithContent('brokerage-positions.csv', (string) file_get_contents(base_path('tests/Support/HouseholdInvest/samples/brokerage-positions.csv')))]);
        preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $m);
        $this->post(route('plan.investments.prices.import.columns.store', $m[1]), ['symbol' => 'Symbol', 'quantity' => 'Quantity', 'price' => 'Price', 'value' => 'Market Value', 'decimal' => '.', 'remember' => '1']);
        $lots = DB::table('lots')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->post(route('plan.investments.prices.import.commit', $m[1]))->assertRedirect(route('plan.investments.prices'));
        $this->assertSame($lots, DB::table('lots')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'No lot changed.');

        // Kept: the file's side only (its name, day and quantities); the difference is worked out now.
        $check = app(PositionsChecks::class)->check($brk);
        $this->assertSame(['brokerage-positions.csv', '2026-10-31'], [$check['file_name'], $check['date']]);
        $this->assertSame(
            array_map(static fn (array $d): array => [$d['symbol'], $d['keep'], $d['file'], [$d['line']]], $expected['differences']),
            array_map(static fn (array $d): array => [$d['symbol'], $d['keep']?->toPlainString(), $d['file'], $d['lines']], $check['differences']),
        );

        $d = $expected['differences'][0];
        $this->get(route('plan.investments', ['date' => '2026-10-31']))->assertOk()
            ->assertSee("Keep has {$d['keep']} {$d['symbol']}, the file {$d['file']}.")
            ->assertSee("From the positions file of Oct 31, 2026 (brokerage-positions.csv, line {$d['line']}).")
            ->assertSee('Keep never changes a lot to match a file: look for an activity that is missing or typed differently, such as a reinvestment.')
            ->assertSee("The positions file says {$d['file']}");
        // On another day the warning stays (it is about the file's day); the row note is only on that day.
        $this->get(route('plan.investments', ['date' => '2026-09-30']))->assertOk()
            ->assertSee("Keep has {$d['keep']} {$d['symbol']}, the file {$d['file']}.")
            ->assertDontSee('The positions file says');

        // An activity that makes Keep's quantity match takes the warning away; nothing is stored to clear.
        $missing = BigDecimal::of($d['file'])->minus($d['keep']);
        app(ActivityService::class)->add(['account_id' => $brk, 'kind' => 'reinvested_dividend', 'date' => '2026-10-30', 'security_id' => $this->ids['securities']['MWIDX'], 'quantity' => (string) $missing, 'amount_minor' => 465]);
        $this->assertSame([], app(PositionsChecks::class)->check($brk)['differences']);
        $this->get(route('plan.investments', ['date' => '2026-10-31']))->assertOk()->assertDontSee("the file {$d['file']}");
    }

    public function test_a_retired_security_leaves_the_pickers_and_keeps_its_history_lots_and_prices(): void
    {
        $this->bare();
        $security = Security::query()->findOrFail($this->ids['securities']['QRTZ']);
        $lots = DB::table('lots')->where('security_id', $security->id)->count();
        $prices = DB::table('security_prices')->where('security_id', $security->id)->count();
        $this->assertGreaterThan(0, $lots);

        $this->get(route('plan.investments.securities.edit', $security))->assertOk()->assertSee('Retire QRTZ');
        $this->post(route('plan.investments.securities.retire', $security))->assertRedirect(route('plan.investments.securities.edit', $security));
        $this->assertNotNull($security->refresh()->retired_at);

        $this->get(route('plan.investments.securities.edit', $security))->assertOk()->assertSee('Bring QRTZ back')->assertSee('Retired changed from no to yes.');
        $this->get(route('plan.investments.securities'))->assertOk()->assertSee(', retired', false);
        $this->assertNotContains($security->id, app(Securities::class)->choosable()->pluck('id')->all());
        $this->assertContains($security->id, app(Securities::class)->choosable($security->id)->pluck('id')->all(), 'An activity that names it can still show it.');
        $this->assertStringNotContainsString('QRTZ · Quartzline Systems', (string) $this->get(route('plan.investments.activity.form', ['sell', 'account' => $this->ids['accounts']['brk']]))->assertOk()->getContent());
        $form = self::addAPriceForm((string) $this->get(route('plan.investments.prices'))->assertOk()->getContent());
        $this->assertStringContainsString('HLI · Harbor Lane Industries', $form);
        $this->assertStringNotContainsString('QRTZ · Quartzline Systems', $form);

        // Its lots, prices, holdings and gains stay.
        $this->assertSame([$lots, $prices], [DB::table('lots')->where('security_id', $security->id)->count(), DB::table('security_prices')->where('security_id', $security->id)->count()]);
        $this->get(route('plan.investments', ['date' => '2026-10-31']))->assertOk()->assertSee('Quartzline Systems, retired', false)->assertSee('$27,154.53');
        $this->get(route('plan.investments.gains', ['account' => $this->ids['accounts']['brk']]))->assertOk()->assertSee('QRTZ');

        $this->post(route('plan.investments.securities.unretire', $security))->assertRedirect();
        $this->assertNull($security->refresh()->retired_at);
        $this->assertContains($security->id, app(Securities::class)->choosable()->pluck('id')->all());
    }

    public function test_the_empty_pages(): void
    {
        $this->get(route('plan.investments'))->assertOk()
            ->assertSee('Keep track of what you own')->assertSee('Add an investment account')->assertSee('Import activity')
            ->assertSee('It is not tax or investment advice.');
        $this->get(route('plan.investments.gains'))->assertOk()->assertSee('No sales yet')->assertSee('See unrealized gains');
        $this->get(route('plan.investments.gains.received'))->assertOk()->assertSee('Nothing received')->assertSee('Record coins received');
        $this->get(route('plan.investments.gains.summary'))->assertOk()->assertSee('No piece sold in 2026 is in the totals.');
        $this->get(route('plan.investments.gains.unrealized'))->assertOk()->assertSee('Value by type');
        $this->get(route('plan.investments', ['date' => '2026-02-30']))->assertRedirect(route('plan.investments'))->assertSessionHasErrors('date');
    }

    /** The "Add a price" form of the Prices page. */
    private static function addAPriceForm(string $html): string
    {
        $at = strpos($html, 'id="pa-title"');

        return $at === false ? '' : substr($html, $at);
    }
}

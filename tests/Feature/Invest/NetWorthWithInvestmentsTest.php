<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Invest\HoldingsValue;
use App\Invest\Prices;
use App\Invest\SymbolsOnDays;
use App\Models\Account;
use App\Money\Money;
use App\Money\Price;
use App\Reports\Reports;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 12, against the fixture with the household under it
 * (tests/Support/HouseholdInvest on top of the year and the 0.4 extension),
 * without changing it or expected.json: net worth at every month end,
 * November 2025 to October 2026, takes each investment account in at its cash
 * plus its holdings' value (expected.json's month_ends: every account's value
 * and net_worth), in the report, its chart, its table and its CSV; Home's
 * Investments figure, group and two new "What needs doing" lines (mockup
 * home); Spending › Accounts with cash and holdings (mockup accounts); the
 * "not advice" line on the report and Accounts, not on Home.
 */
class NetWorthWithInvestmentsTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    /** @var array<string, int> the fixture's account keys => ids */
    private array $investAccounts = [];

    private function withInvestments(string $now): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC'));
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

        $symbols = new SymbolsOnDays;
        foreach (InvestFixture::priceRows() as [$date, $symbol, $price]) {
            $id = $symbols->find($symbol, $date);
            if ($id !== null) {
                app(Prices::class)->add($id, $date, Price::of($price));
            }
        }
        $this->investAccounts = $accounts;

        // Building the household moves the clock as it goes; the pages are looked at from $now.
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC'));
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
    }

    public function test_net_worth_at_every_month_end_takes_the_investments_in(): void
    {
        $this->withInvestments('2026-12-14 12:00');
        $expected = InvestFixture::expected()['month_ends'];
        $report = app(Reports::class)->netWorth('2025-11', '2026-10');

        $this->assertSame(['Checking, savings and cash', 'Credit cards', 'Loans', 'Investments', 'Other'], $report->groups());
        $this->assertCount(12, $expected);
        $values = app(HoldingsValue::class)->byAccountOn(array_column($expected, 'date'));

        foreach ($expected as $end) {
            $row = $report->rows[substr($end['date'], 0, 7)];
            $this->assertSame($end['date'], $row['day']);
            $investments = array_sum(array_column($end['accounts'], 'value'));
            $this->assertSame($investments, $row['groups']['Investments']->minor(), "Investments on {$end['date']}.");
            $this->assertSame($end['net_worth'], $row['net']->minor(), "Net worth on {$end['date']}.");
            $this->assertSame(0, $row['groups']['Other']->minor(), 'The HSA is an investment account now.');
            foreach ($end['accounts'] as $key => $a) {
                $this->assertSame($a['holdings_value'], ($values[$end['date']][$this->investAccounts[$key]] ?? Money::zero())->minor(), "{$key}'s holdings on {$end['date']}.");
            }
        }

        // The mockup's first and last rows.
        $nov = $report->rows['2025-11'];
        $this->assertSame([1758223, -165160, -1915636, 5580995, 0], array_map(static fn (Money $m): int => $m->minor(), array_values($nov['groups'])));
        $this->assertSame([2501548, -246297, -1607219, 6040538, 6688570, -8627], [...array_values(array_map(static fn (Money $m): int => $m->minor(), array_slice($report->rows['2026-10']['groups'], 0, 4))), $report->rows['2026-10']['net']->minor(), $report->rows['2026-10']['change']->minor()]);

        // The page: the sentence, the dashed line in the legend, the table's column and the "not advice" line.
        $this->get(route('reports.net-worth', ['from' => '2025-11', 'to' => '2026-10']))->assertOk()
            ->assertSee('Net worth was $66,885.70 on Oct 31, 2026, from $52,584.22 on Nov 30, 2025; the investment accounts were $60,405.38 of it.')
            ->assertSee('<span class="swatch dashed"></span>Investment accounts', false)
            ->assertSee('class="line invest"', false)
            ->assertSeeInOrder(['Investments', 'Net worth', 'Change', 'Nov 30, 2025', '$17,582.23', '−$1,651.60', '−$19,156.36', '$55,809.95', '$0.00', '$52,584.22'], false)
            ->assertSeeInOrder(['Oct 31, 2026', '$25,015.48', '−$2,462.97', '−$16,072.19', '$60,405.38', '$0.00', '$66,885.70', '−$86.27'], false)
            ->assertSee('It is not tax or investment advice.');

        $csv = (string) $this->get(route('reports.net-worth', ['from' => '2025-11', 'to' => '2026-10', 'format' => 'csv']))->assertOk()->getContent();
        $this->assertStringContainsString("Month end,\"Checking, savings and cash\",Credit cards,Loans,Investments,Other,Net worth,Change\r\n", $csv);
        $this->assertStringContainsString("2026-10-31,25015.48,-2462.97,-16072.19,60405.38,0.00,66885.70,-86.27\r\n", $csv);
    }

    public function test_home_and_accounts_count_each_investment_account_as_cash_plus_holdings(): void
    {
        $this->withInvestments('2026-10-31 12:00');
        $end = array_values(array_filter(InvestFixture::expected()['month_ends'], static fn (array $e): bool => $e['date'] === '2026-10-31'))[0];

        $home = app(Balances::class)->home('2026-10-31');
        $this->assertSame([6040538, 5, 6688570], [$home->investments->minor(), $home->investmentAccounts, $home->net->minor()]);
        $group = array_values(array_filter($home->groups, static fn ($g): bool => $g->label === 'Investments'))[0];
        $keys = array_flip($this->investAccounts);
        foreach ($group->accounts as $row) {
            $a = $end['accounts'][$keys[$row['account']->id]];
            $this->assertSame([$a['value'], $a['cash'], $a['holdings_value']], [$row['balance']->minor(), $row['cash']->minor(), $row['holdings']->minor()]);
        }

        // A positions file for the brokerage, so Home has its difference to say.
        $upload = $this->post(route('plan.investments.prices.import.upload'), ['kind' => 'positions', 'account' => $this->investAccounts['brk'], 'date' => '2026-10-31', 'file' => UploadedFile::fake()->createWithContent('brokerage-positions.csv', (string) file_get_contents(base_path('tests/Support/HouseholdInvest/samples/brokerage-positions.csv')))]);
        preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $m);
        $this->post(route('plan.investments.prices.import.columns.store', $m[1]), ['symbol' => 'Symbol', 'quantity' => 'Quantity', 'price' => 'Price', 'value' => 'Market Value', 'decimal' => '.', 'remember' => '1']);
        $this->post(route('plan.investments.prices.import.commit', $m[1]))->assertRedirect(route('plan.investments.prices'));

        $html = (string) $this->get(route('home'))->assertOk()
            ->assertSeeInOrder(['What needs doing', 'MWIDX: Keep has 165.198708, the positions file 165.512300', 'Harborview Brokerage, checked Oct 31', 'Lantern Mills Group has no price', 'Valued at cost, ', '$410.00'], false)
            ->assertSeeInOrder(['Investments', '$60,405.38', '5 accounts, cash and holdings', 'Net worth', '$66,885.70'], false)
            ->assertSeeInOrder(['Investments', '$60,405.38', 'Harborview Brokerage', 'Cash $18,844.90 · holdings $7,420.83', '$26,265.73'], false)
            ->assertSee("An investment account's balance is its cash plus its holdings at the latest prices on or before the day", false)
            ->getContent();
        $this->assertStringNotContainsString('It is not tax or investment advice.', $html, 'No "not advice" line on Home.');

        $this->get(route('accounts.index'))->assertOk()
            ->assertSeeInOrder(['Harborview Brokerage', '$26,265.73', 'Cash $18,844.90 · holdings $7,420.83'], false)
            ->assertSeeInOrder(['Hardware wallet', '$8,751.05', 'Cash $0.00 · holdings $8,751.05'], false)
            ->assertSee('It is not tax or investment advice.');

        // The cash ledger itself is unchanged: on() is still the cash.
        $this->assertSame($end['accounts']['brk']['cash'], app(Balances::class)->on(Account::query()->findOrFail($this->investAccounts['brk']), '2026-10-31')->minor());
    }

    public function test_without_investment_accounts_nothing_changes(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00', 'UTC'));
        $this->buildThePlan();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00', 'UTC'));
        Carbon::setTestNow(Carbon::parse('2026-12-14 12:00', 'UTC'));
        $report = app(Reports::class)->netWorth('2025-11', '2026-10');
        $this->assertSame(['Checking, savings and cash', 'Credit cards', 'Loans', 'Other'], $report->groups());
        $this->assertFalse($report->hasInvestments());
        $this->get(route('reports.net-worth', ['from' => '2025-11', 'to' => '2026-10']))->assertOk()
            ->assertDontSee('Investment accounts')->assertDontSee('It is not tax or investment advice.');
        $this->get(route('home'))->assertOk()->assertDontSee('cash and holdings');
        $this->get(route('accounts.index'))->assertOk()->assertDontSee('It is not tax or investment advice.');
        $this->assertSame([], app(HoldingsValue::class)->byAccount('2026-10-31'));
    }
}

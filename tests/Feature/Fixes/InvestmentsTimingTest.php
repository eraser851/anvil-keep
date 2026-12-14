<?php

namespace Tests\Feature\Fixes;

use App\Invest\ActivityService;
use App\Invest\Lots;
use App\Support\Month;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\TenYearHousehold;
use Tests\TestCase;

/**
 * Keep 0.5, step 13 (the plan's risk "Text quantities are slower": "the
 * ten-year fixture's timing test extended with five years of activity"; step
 * 12's decision (sss)): the ten-year household of Keep 0.3's timing test
 * (tests/Support/TenYearHousehold.php, about 10,000 transactions) with five
 * years of investments on top, made up here: a taxable brokerage, a
 * tax-advantaged retirement account, a crypto exchange and a wallet, twelve
 * securities and coins, about 1,400 activities (monthly and twice-monthly
 * buys, weekly coin buys, quarterly dividends with one reinvested, quarterly
 * and yearly sales, one fund at average cost, monthly staking rewards, and a
 * coin moved to the wallet twice a year with its network fee) and a price for
 * each at every month end: 720.
 *
 * Like the ten-year household it is written straight into the tables (no
 * cash rows, no history), then the lots are worked out once, because it is
 * about how long the pages take. Each investment page, Home, Accounts and the
 * net-worth report (twelve months and all five years) must answer within
 * LIMIT seconds on SQLite the second time it is opened, and adding one
 * activity (which works every lot out again) within LIMIT too.
 *
 * Set KEEP_TIMINGS=1 to print each time.
 */
class InvestmentsTimingTest extends TestCase
{
    use RunsOnEngines;

    /** Seconds a page, or adding an activity, may take. */
    private const LIMIT = 1.5;

    private const MONTHS = 60;

    /** @var array<string, int> */
    private array $accounts = [];

    /** @var array<string, int> */
    private array $securities = [];

    /** @var array<string, int> symbol => price in cents at the first month end */
    private const START = [
        'OAKS' => 4210, 'PINE' => 11875, 'CEDR' => 2650, 'BIRC' => 8820, 'ALDR' => 31540,
        'MPLX' => 1480, 'ELMX' => 2295, 'ASHX' => 6710, 'WLWE' => 21030, 'LRCE' => 9415,
        'BTC' => 1650000, 'ETH' => 120000,
    ];

    private int $count = 0;

    public function test_the_investment_pages_answer_in_time_with_five_years_of_activity(): void
    {
        $today = now()->toImmutable();
        $household = (new TenYearHousehold($today))->build();
        $this->assertGreaterThan(9000, $household->transactions);

        $this->buildInvestments($today);
        $this->assertGreaterThan(1300, $this->count);
        $this->assertGreaterThan(1200, DB::table('lots')->count());

        $last = Month::of($today);
        $first = Month::add($last, -(self::MONTHS - 1));
        $pages = [
            'Holdings' => route('plan.investments'),
            'A holding' => route('plan.investments.holding', [$this->accounts['brokerage'], $this->securities['OAKS']]),
            'A holding, average cost' => route('plan.investments.holding', [$this->accounts['retirement'], $this->securities['MPLX']]),
            'Gains, realized' => route('plan.investments.gains'),
            'Gains, unrealized' => route('plan.investments.gains.unrealized'),
            'Gains, the summary' => route('plan.investments.gains.summary', ['year' => substr(Month::add($last, -12), 0, 4)]),
            'Received coins' => route('plan.investments.gains.received'),
            'Activity' => route('plan.investments.activity'),
            'A sale, the form' => route('plan.investments.activity.form', ['kind' => 'sell', 'account' => $this->accounts['brokerage'], 'security' => $this->securities['OAKS']]),
            'Prices' => route('plan.investments.prices'),
            'Home' => route('home'),
            'Accounts' => route('accounts.index'),
            'Net worth, 12 months' => route('reports.net-worth', ['from' => Month::add($last, -11), 'to' => $last]),
            'Net worth, five years' => route('reports.net-worth', ['from' => $first, 'to' => $last]),
        ];

        $times = [];

        foreach ($pages as $name => $url) {
            $this->get($url)->assertOk();
            // The test keeps one application between requests, and each route its controller: a
            // controller's own memory (Gains keeps its replay) would make the second request free.
            // Each request of a real install starts afresh, so the timed one does too.
            foreach (Route::getRoutes() as $route) {
                $route->flushController();
            }
            $start = hrtime(true);
            $this->get($url)->assertOk();
            $times[$name] = (hrtime(true) - $start) / 1e9;
        }

        // Adding one activity works out every lot again (App\Invest\Lots::rebuild()), with its cash.
        $start = hrtime(true);
        app(ActivityService::class)->add([
            'account_id' => $this->accounts['brokerage'], 'kind' => 'buy', 'date' => $today->format('Y-m-d'), 'security_id' => $this->securities['PINE'],
            'quantity' => '2.000000', 'price' => null, 'amount_minor' => 25000, 'fee_minor' => 0,
        ]);
        $times['Adding a buy'] = (hrtime(true) - $start) / 1e9;

        if (getenv('KEEP_TIMINGS') === '1') {
            fwrite(STDERR, sprintf("\n%d activities, %d lots, %d sale pieces, %d prices\n", DB::table('investment_activities')->count(), DB::table('lots')->count(), DB::table('sale_pieces')->count(), DB::table('security_prices')->count()));
            fwrite(STDERR, implode("\n", array_map(fn (string $n, float $s): string => sprintf('%-26s %.3f s', $n, $s), array_keys($times), $times))."\n");
        }

        foreach ($times as $name => $seconds) {
            $this->assertLessThan(self::LIMIT, $seconds, sprintf('%s took %.2f s with five years of investments.', $name, $seconds));
        }
    }

    private function buildInvestments(CarbonImmutable $today): void
    {
        $now = $today->format('Y-m-d H:i:s');
        $last = Month::of($today);
        $first = Month::add($last, -(self::MONTHS - 1));
        $opening = Month::first($first)->subDay()->format('Y-m-d');

        foreach ([['brokerage', 'Oak Street Brokerage', 'brokerage', false, 500000], ['retirement', 'Retirement IRA', 'retirement', true, 200000], ['exchange', 'Coin exchange', 'crypto_exchange', false, 300000], ['wallet', 'Cold wallet', 'crypto_wallet', false, 0]] as [$key, $name, $kind, $tax, $cash]) {
            $this->accounts[$key] = (int) DB::table('accounts')->insertGetId(['name' => $name, 'kind' => $kind, 'tax_advantaged' => $tax, 'opening_balance_minor' => $cash, 'opening_date' => $opening, 'created_at' => $now, 'updated_at' => $now]);
        }

        $types = ['OAKS' => 'stock', 'PINE' => 'stock', 'CEDR' => 'stock', 'BIRC' => 'stock', 'ALDR' => 'stock', 'MPLX' => 'fund', 'ELMX' => 'fund', 'ASHX' => 'fund', 'WLWE' => 'etf', 'LRCE' => 'etf', 'BTC' => 'crypto', 'ETH' => 'crypto'];
        $scales = ['BTC' => 8, 'ETH' => 18];

        foreach ($types as $symbol => $type) {
            $this->securities[$symbol] = (int) DB::table('securities')->insertGetId(['symbol' => $symbol, 'name' => 'Made-up '.$symbol, 'type' => $type, 'scale' => $scales[$symbol] ?? 6, 'created_at' => $now, 'updated_at' => $now]);
        }

        DB::table('holding_methods')->insert(['account_id' => $this->accounts['retirement'], 'security_id' => $this->securities['MPLX'], 'method' => 'average', 'fixed_at' => null, 'created_at' => $now, 'updated_at' => $now]);

        // A price at every month end, rising a little each month with a wobble; activity is at these prices.
        $prices = [];
        $rows = [];
        foreach (Month::range($first, $last) as $n => $month) {
            foreach (self::START as $symbol => $cents) {
                $price = intdiv($cents * (1000 + 6 * $n + (($n * 7 + strlen($symbol)) % 11) * 4), 1000);
                $prices[$month][$symbol] = $price;
                $rows[] = ['security_id' => $this->securities[$symbol], 'date' => Month::last($month)->format('Y-m-d'), 'price' => BigDecimal::ofUnscaledValue($price, 2)->toScale(2)->__toString(), 'source' => 'price_csv', 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('security_prices')->insert($chunk);
        }

        $quantity = static fn (int $cents, int $price, int $scale): string => BigDecimal::of($cents)->dividedBy($price, $scale, RoundingMode::Down)->__toString();
        $day = static fn (string $month, int $d): string => Month::first($month)->addDays(min($d, (int) Month::first($month)->daysInMonth) - 1)->format('Y-m-d');
        $todayText = $today->format('Y-m-d');

        foreach (Month::range($first, $last) as $n => $month) {
            $p = $prices[$month];

            foreach (['OAKS', 'PINE', 'CEDR', 'BIRC', 'ALDR'] as $i => $symbol) {
                $cents = 30000 + 1000 * $i;
                $this->add('brokerage', 'buy', $day($month, 5), $symbol, ['quantity' => $quantity($cents, $p[$symbol], 6), 'amount_minor' => $cents, 'fee_minor' => 0], $todayText);
            }

            foreach ([5, 20] as $d) {
                foreach (['MPLX', 'ELMX', 'ASHX', 'WLWE', 'LRCE'] as $i => $symbol) {
                    $cents = 20000 + 500 * $i;
                    $this->add('retirement', 'buy', $day($month, $d), $symbol, ['quantity' => $quantity($cents, $p[$symbol], 6), 'amount_minor' => $cents, 'fee_minor' => 0], $todayText);
                }
            }

            foreach ([1, 8, 15, 22] as $d) {
                $this->add('exchange', 'buy', $day($month, $d), 'BTC', ['quantity' => $quantity(5000, $p['BTC'], 8), 'amount_minor' => 5000, 'fee_minor' => 99], $todayText);
            }
            $this->add('exchange', 'buy', $day($month, 10), 'ETH', ['quantity' => $quantity(10000, $p['ETH'], 18), 'amount_minor' => 10000, 'fee_minor' => 149], $todayText);
            $this->add('exchange', 'received', $day($month, 28), 'ETH', ['quantity' => $quantity(37, $p['ETH'], 18), 'amount_minor' => 37, 'memo' => 'staking reward'], $todayText);

            if ($n % 3 === 2) {
                foreach (['OAKS', 'PINE', 'CEDR', 'BIRC'] as $i => $symbol) {
                    $this->add('brokerage', 'dividend', $day($month, 15), $symbol, ['amount_minor' => 1234 + 111 * $i + 7 * $n], $todayText);
                }
                $this->add('brokerage', 'reinvested_dividend', $day($month, 15), 'ALDR', ['quantity' => $quantity(2500 + 9 * $n, $p['ALDR'], 6), 'amount_minor' => 2500 + 9 * $n], $todayText);
                $sold = ['OAKS', 'PINE', 'CEDR', 'BIRC', 'ALDR'][intdiv($n, 3) % 5];
                $this->add('brokerage', 'sell', $day($month, 25), $sold, ['quantity' => '1.000000', 'amount_minor' => $p[$sold], 'fee_minor' => 0], $todayText);
            }

            if ($n % 12 === 11) {
                $this->add('retirement', 'sell', $day($month, 26), 'MPLX', ['quantity' => '10.000000', 'amount_minor' => 10 * $p['MPLX'], 'fee_minor' => 0], $todayText);
            }

            if ($n % 6 === 5) {
                $out = $this->add('exchange', 'transfer_out', $day($month, 27), 'BTC', ['quantity' => '0.01000000', 'fee_quantity' => '0.00001000', 'fee_minor' => intdiv($p['BTC'], 100000), 'other_account_id' => $this->accounts['wallet']], $todayText);
                $in = $this->add('wallet', 'transfer_in', $day($month, 27), 'BTC', ['quantity' => '0.00999000', 'other_account_id' => $this->accounts['exchange']], $todayText);
                if ($out !== null && $in !== null) {
                    DB::table('investment_activities')->where('id', $out)->update(['peer_activity_id' => $in]);
                    DB::table('investment_activities')->where('id', $in)->update(['peer_activity_id' => $out]);
                }
            }
        }

        app(Lots::class)->rebuild();
    }

    /** One activity written straight into the table; none after today. */
    private function add(string $account, string $kind, string $date, string $symbol, array $fields, string $today): ?int
    {
        if ($date > $today) {
            return null;
        }

        $this->count++;
        $at = $date.' 09:00:00';

        return (int) DB::table('investment_activities')->insertGetId([
            'account_id' => $this->accounts[$account], 'security_id' => $this->securities[$symbol], 'kind' => $kind, 'date' => $date,
            'basis_unknown' => false, 'created_at' => $at, 'updated_at' => $at,
        ] + $fields);
    }
}

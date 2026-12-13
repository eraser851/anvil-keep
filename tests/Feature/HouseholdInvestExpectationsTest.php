<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Keep 0.5's fixture extension: its expected figures (HouseholdInvest/
 * expected.json) are what HouseholdInvest/expectations.php works out from
 * invest.json and its sample files, so a change to the data cannot leave them
 * stale. The figures worked out by hand (HouseholdInvest/WORKED.md) guard the
 * script itself: each is written out here as a number, not read from the
 * script. No Keep code is used; the investment code does not exist yet.
 */
class HouseholdInvestExpectationsTest extends TestCase
{
    private static function expected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/HouseholdInvest/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require base_path('tests/Support/HouseholdInvest/expectations.php');
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(base_path('tests/Support/HouseholdInvest/expected.json')), $json);
    }

    public function test_the_scripts_own_cross_checks_pass(): void
    {
        // Pieces add up to each sale's net proceeds, basis in = basis sold + open per security, every
        // sample row imports as its fixture activity, October's totals agree with the 0.2 figures, the
        // splits, the cash in lieu, the symbol change and the interest each checked.
        $checks = self::expected()['checks'];

        $this->assertSame(99, $checks['total']);
        $this->assertSame([], $checks['failed']);
    }

    public function test_the_holding_period_by_hand(): void
    {
        $cases = [];
        foreach (self::expected()['term_cases'] as $c) {
            $cases[$c['acquired'].' '.$c['sold']] = $c['term'];
        }

        // A month's last day runs to that month's last day a year later (pending the preparer's confirmation).
        $this->assertSame('short', $cases['2023-02-28 2024-02-29']);
        $this->assertSame('long', $cases['2023-02-28 2024-03-01']);
        $this->assertSame('short', $cases['2024-02-29 2025-02-28']);
        $this->assertSame('long', $cases['2024-02-29 2025-03-01']);
        $this->assertSame('short', $cases['2024-01-31 2025-01-31']);
        $this->assertSame('long', $cases['2024-01-31 2025-02-01']);
        $this->assertSame('short', $cases['2025-04-30 2026-04-30']);
        $this->assertSame('long', $cases['2027-02-28 2028-03-01']);
    }

    public function test_the_sale_pieces_by_hand(): void
    {
        $pieces = [];
        foreach (self::expected()['sale_pieces'] as $p) {
            $pieces[$p['sale'].' '.$p['origin']] = [$p['quantity'], $p['proceeds'], $p['basis'], $p['gain'], $p['term']];
        }

        $this->assertCount(13, $pieces);
        $this->assertSame(['5.000000', 27955, 23615, 4340, 'long'], $pieces['a13 a02']);
        $this->assertSame(['0.01000000', 87062, 90697, -3635, 'short'], $pieces['a14 a08']);
        $this->assertSame(['50.000000', 59605, null, null, 'long'], $pieces['a17 a05']);
        $this->assertSame(['0.02000000', 170240, 181395, -11155, 'short'], $pieces['a21 a08']);
        // Chosen lots on April 30, 2026: the April 30, 2025 lot is sold on its anniversary, so short.
        $this->assertSame(['8.000000', 46802, 42432, 4370, 'long'], $pieces['a22 a03']);
        $this->assertSame(['12.000000', 70203, 60888, 9315, 'short'], $pieces['a22 a04']);
        $this->assertSame(['10.000000', 88050, 81200, 6850, 'short'], $pieces['a26 a10']);
        // August 14, 2026: both terms in one sale, after the 4:1 split.
        $this->assertSame(['120.000000', 325343, 271530, 53813, 'long'], $pieces['a28 a01']);
        $this->assertSame(['10.000000', 27112, 25711, 1401, 'short'], $pieces['a28 a09']);
        // The network fee on the withdrawal: a small sale at its dollar value.
        $this->assertSame(['0.00001200', 114, 109, 5, 'short'], $pieces['a29 a08']);
        // The fund at average cost: $2,978.18 of the pool's $5,117.28, oldest shares first.
        $this->assertSame(['209.382712', 297323, 271121, 26202, 'long'], $pieces['a32 a07']);
        $this->assertSame(['20.617288', 29277, 26697, 2580, 'short'], $pieces['a32 a11']);
        // Cash in lieu after the 1-for-10 reverse split: the half share from the earliest lot (Keep's documented choice).
        $this->assertSame(['0.500000', 1470, 1560, -90, 'short'], $pieces['a41 a38']);
    }

    public function test_the_reverse_split_cash_in_lieu_symbol_change_and_interest_by_hand(): void
    {
        $e = self::expected();
        $lotsAfter = static function (string $activity, string $key) use ($e): array {
            $step = array_values(array_filter($e['steps'], static fn (array $s): bool => $s['activity'] === $activity))[0];

            return array_map(static fn (array $l): array => [$l['origin'], $l['quantity_open'], $l['basis_open']], $step['lots_after'][$key]);
        };

        // 1 for 10: 250 and 125 shares become 25 and 12.5, basis and dates unchanged; nothing below the scale dropped.
        $this->assertSame([['a38', '25.000000', 77995], ['a39', '12.500000', 36120]], $lotsAfter('a40', 'brk|PNWD'));
        $this->assertSame([], $e['split_dropped']);
        // The half share paid in cash comes from the earliest lot: 779.95 x 0.5 / 25 = 15.599, so $15.60.
        $this->assertSame([['a38', '24.500000', 76435], ['a39', '12.500000', 36120]], $lotsAfter('a41', 'brk|PNWD'));
        // The symbol change: LNTN shows as LNMG from August 3, 2026; its lot is untouched.
        $this->assertSame([['a06', '20.000000', 41000]], $lotsAfter('a37', 'brk|LNTN'));
        $this->assertSame(['LNTN', 'LNMG'], array_column($e['symbols']['LNTN'], 'symbol'));
        $this->assertSame(['LNTN', 'LNMG'], [$e['month_ends'][8]['accounts']['brk']['holdings']['LNTN']['shown_as'], $e['month_ends'][9]['accounts']['brk']['holdings']['LNTN']['shown_as']]);
        // Interest on the brokerage's cash: income in September 2026.
        $this->assertSame(837, $e['income_and_spending_by_month']['2026-09']['money_in_added']['Income › Interest']);
    }

    public function test_the_summaries_by_hand(): void
    {
        $s = self::expected()['summaries'];

        // [proceeds, basis, gain, pieces]
        $this->assertSame([87062, 90697, -3635, 1], array_values($s['2025']['short']));
        $this->assertSame([27955, 23615, 4340, 1], array_values($s['2025']['long']));
        $this->assertSame([298416, 296360, 2056, 6], array_values($s['2026']['short']));
        $this->assertSame([669468, 585083, 84385, 3], array_values($s['2026']['long']));
        $this->assertSame([1, 1], [$s['2026']['left_out_basis_missing'], $s['2026']['left_out_tax_advantaged']]);
        $this->assertSame([0, 0], [$s['2025']['left_out_basis_missing'], $s['2025']['left_out_tax_advantaged']]);
        $this->assertSame(['a27'], array_column($s['2026']['received_listed_apart'], 'activity'));
    }

    public function test_lots_values_and_net_worth_by_hand(): void
    {
        $e = self::expected();

        // What arrives in the wallet: 0.12344478 BTC, the fee's basis left behind.
        $wallet = array_values(array_filter($e['steps'], static fn (array $s): bool => $s['activity'] === 'a30'))[0]['lots_after']['wal|BTC'];
        $this->assertSame([['0.01998800', 181285], ['0.08000000', 707520], ['0.02345678', 181756]], array_map(static fn (array $l): array => [$l['quantity_open'], $l['basis_open']], $wallet));

        // Unrealized on October 31, 2026: each holding's value is its whole quantity x the price, rounded once.
        $this->assertSame([2715453, 2342859, 372594, '15.9'], array_values($e['unrealized']['total']));
        $holdings = [];
        foreach ($e['unrealized']['holdings'] as $h) {
            $holdings[$h['account'].' '.$h['symbol']] = [$h['value'], $h['basis_open'], $h['gain'], $h['gain_percent'], $h['label']];
        }
        $this->assertSame([875105, 712290, 162815, '22.9', null], $holdings['wal BTC']);
        // 165.198708 x $14.83 = 2,449.8968..., so $2,449.90 (per lot it was $2,449.89).
        $this->assertSame([244990, 213910, 31080, '14.5', null], $holdings['brk MWIDX']);
        $this->assertSame([118770, 112555, 6215, '5.5', null], $holdings['brk PNWD']);
        // Never priced: at cost, gain $0.00, no percent.
        $this->assertSame([41000, 41000, 0, null, 'at cost (no price)'], $holdings['brk LNTN']);

        // Net worth at the first and last month ends, with and without investments.
        $this->assertSame(['2025-11-30', -49075, 5258422], [$e['month_ends'][0]['date'], $e['month_ends'][0]['net_worth_before'], $e['month_ends'][0]['net_worth']]);
        $this->assertSame(['2026-10-31', 989320, 6688570], [$e['month_ends'][11]['date'], $e['month_ends'][11]['net_worth_before'], $e['month_ends'][11]['net_worth']]);
        $this->assertSame([1884490, 742083], [$e['month_ends'][11]['accounts']['brk']['cash'], $e['month_ends'][11]['accounts']['brk']['holdings_value']]);
        $this->assertSame([141288, 200405], [$e['month_ends'][11]['accounts']['hsa']['cash'], $e['month_ends'][11]['accounts']['hsa']['holdings_value']]);
        // March 31, 2026 values QRTZ at February's price (no March price).
        $this->assertSame([true, '2026-02-28'], [$e['month_ends'][4]['accounts']['brk']['holdings']['QRTZ']['old_price'], $e['month_ends'][4]['accounts']['brk']['holdings']['QRTZ']['price_date']]);

        // October 2026: spending and the budget unchanged by $2,311.95 of trade legs.
        $this->assertSame([515223, 642448, 515223, 746418], [$e['october_2026']['total_out'], $e['october_2026']['total_in'], $e['october_2026']['budget_spent_all'], $e['october_2026']['if_legs_counted_total_out']]);
    }

    public function test_the_sample_files_by_hand(): void
    {
        $i = self::expected()['imports'];

        $this->assertSame([20, 18, [5], [12], [8]], [$i['brokerage']['rows'], count($i['brokerage']['imported']), array_column($i['brokerage']['duplicates'], 'line'), array_column($i['brokerage']['unknown_actions'], 'line'), array_column($i['brokerage']['sign_flipped'], 'line')]);
        $this->assertSame([12, 8, [5], [9], [3]], [$i['exchange']['rows'], count($i['exchange']['imported']), array_column($i['exchange']['duplicates'], 'line'), array_column($i['exchange']['unknown_actions'], 'line'), array_column($i['exchange']['sign_flipped'], 'line')]);
        $this->assertSame([['line' => 8, 'reason' => 'Coin for coin needs a dollar value.'], ['line' => 10, 'reason' => 'The network fee needs a dollar value.']], $i['exchange']['refused']);
        $this->assertSame([96, 95, ['LNTN']], [$i['prices']['rows'], $i['prices']['read'], $i['prices']['never_priced']]);
        $this->assertSame([['symbol' => 'MWIDX', 'keep' => '165.198708', 'file' => '165.512300', 'line' => 5]], $i['positions']['differences']);
    }
}

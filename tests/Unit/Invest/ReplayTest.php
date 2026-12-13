<?php

namespace Tests\Unit\Invest;

use App\Invest\Activity;
use App\Invest\ActivityKind as K;
use App\Invest\HoldingValue;
use App\Invest\Lot;
use App\Invest\LotMethod;
use App\Invest\Replay;
use App\Invest\ReplayResult;
use App\Invest\SalePiece;
use App\Money\Money;
use App\Money\Price;
use App\Support\KeepException;
use Tests\TestCase;

/**
 * The replay's rules one at a time (Keep 0.5, plan sections C to F, and the
 * edge cases of "Done when"), on small made-up holdings worked by hand. The
 * whole fixture is ReplayFixtureTest's.
 */
class ReplayTest extends TestCase
{
    private const SCALES = ['S' => 6, 'F' => 6, 'BTC' => 8, 'ETH' => 18];

    /** @param  list<Activity>  $activities */
    private static function replay(array $activities, array $methods = []): ReplayResult
    {
        return (new Replay(self::SCALES, $methods))->run($activities);
    }

    private static function buy(string $id, string $date, string $quantity, int $cost, int $fee = 0, string $security = 'S', string $account = 'A'): Activity
    {
        return new Activity($id, $account, K::Buy, $date, $security, $quantity, $cost, $fee);
    }

    private static function sell(string $id, string $date, string $quantity, int $proceeds, int $fee = 0, ?array $picks = null, string $security = 'S', string $account = 'A'): Activity
    {
        return new Activity($id, $account, K::Sell, $date, $security, $quantity, $proceeds, $fee, picks: $picks);
    }

    /** @return list<array{0: string, 1: string, 2: int|null}> origin, quantity open, basis open */
    private static function open(ReplayResult $result, string $key): array
    {
        return array_map(static fn (Lot $l): array => [(string) $l->originActivityId, $l->quantityOpen->toPlainString(), $l->basisOpen?->minor()], $result->openLots()[$key] ?? []);
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: int|null, 4: string}> origin, quantity, proceeds, basis, term */
    private static function pieces(ReplayResult $result): array
    {
        return array_map(static fn (SalePiece $p): array => [(string) $p->originActivityId, $p->quantity->toPlainString(), $p->proceeds->minor(), $p->basis?->minor(), $p->term->value], $result->pieces);
    }

    private function assertRefused(string $message, callable $run): void
    {
        try {
            $run();
            $this->fail('It was not refused: '.$message);
        } catch (KeepException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_part_of_a_lot_takes_its_share_and_the_lot_keeps_the_rest(): void
    {
        // The plan's example: 10 shares, $1,503.27; 4 sold: $601.31, and the 6 left keep $901.96.
        $result = self::replay([self::buy('b1', '2026-01-05', '10', 150327), self::sell('s1', '2026-02-05', '4', 80000)]);

        $this->assertSame([['b1', '4.000000', 80000, 60131, 'short']], self::pieces($result));
        $this->assertSame([['b1', '6.000000', 90196]], self::open($result, 'A|S'));
    }

    public function test_a_sale_across_lots_shares_its_proceeds_the_last_piece_taking_the_rest(): void
    {
        // The plan's example: $5,400.01 for 30 shares, 20 from A and 10 from B: $3,600.01 and $1,800.00.
        $result = self::replay([self::buy('a', '2026-01-05', '20', 200000), self::buy('b', '2026-01-06', '10', 100000), self::sell('s', '2026-03-01', '30', 540001)]);

        $this->assertSame([['a', '20.000000', 360001, 200000, 'short'], ['b', '10.000000', 180000, 100000, 'short']], self::pieces($result));
        $this->assertSame([], self::open($result, 'A|S'));
    }

    public function test_a_buys_basis_is_cost_plus_fee_and_a_sales_proceeds_less_fee(): void
    {
        $result = self::replay([self::buy('b', '2026-01-05', '10', 102350, 495), self::sell('s', '2026-02-05', '10', 110000, 495)]);

        $this->assertSame([['b', '10.000000', 109505, 102845, 'short']], self::pieces($result));
        $this->assertSame(6660, $result->pieces[0]->gain()->minor());
    }

    public function test_a_sale_across_a_long_and_a_short_lot(): void
    {
        $result = self::replay([self::buy('old', '2024-03-12', '10', 10000), self::buy('new', '2025-11-18', '10', 20000), self::sell('s', '2026-08-14', '15', 45000)]);

        $this->assertSame([['old', '10.000000', 30000, 10000, 'long'], ['new', '5.000000', 15000, 10000, 'short']], self::pieces($result));
    }

    public function test_selling_more_than_is_held_is_refused(): void
    {
        $this->assertRefused('10.000001 is more than the 10.000000 held', fn () => self::replay([self::buy('b', '2026-01-05', '10', 1000), self::sell('s', '2026-02-05', '10.000001', 1000)]));
        // Selling before the buy's date: nothing held yet.
        $this->assertRefused('is more than the 0.000000 held', fn () => self::replay([self::sell('s', '2026-01-04', '1', 100), self::buy('b', '2026-01-05', '10', 1000)]));
    }

    public function test_chosen_lots_are_taken_as_named(): void
    {
        $result = self::replay([
            self::buy('a', '2025-01-05', '15', 79560), self::buy('b', '2025-04-30', '20', 101480), self::buy('c', '2025-06-01', '5', 5000),
            self::sell('s', '2026-04-30', '20', 117005, picks: [['origin' => 'b', 'quantity' => '12'], ['origin' => 'a', 'quantity' => '8']]),
        ]);

        // In the order given: b first; b on its anniversary is short.
        $this->assertSame([['b', '12.000000', 70203, 60888, 'short'], ['a', '8.000000', 46802, 42432, 'long']], self::pieces($result));
        $this->assertSame([['a', '7.000000', 37128], ['b', '8.000000', 40592], ['c', '5.000000', 5000]], self::open($result, 'A|S'));
    }

    public function test_chosen_lots_that_do_not_add_up_or_name_a_lot_not_held_are_refused(): void
    {
        $buys = [self::buy('a', '2025-01-05', '15', 1500), self::buy('b', '2025-04-30', '20', 2000)];

        $this->assertRefused('The chosen lots add up to 19.000000, not the 20.000000 sold', fn () => self::replay([...$buys, self::sell('s', '2026-01-01', '20', 100, picks: [['origin' => 'a', 'quantity' => '8'], ['origin' => 'b', 'quantity' => '11']])]));
        $this->assertRefused('The lot from activity a doesn\'t hold the 16 chosen from it', fn () => self::replay([...$buys, self::sell('s', '2026-01-01', '20', 100, picks: [['origin' => 'a', 'quantity' => '16'], ['origin' => 'b', 'quantity' => '4']])]));
        $this->assertRefused('The lot from activity zz doesn\'t hold', fn () => self::replay([...$buys, self::sell('s', '2026-01-01', '1', 100, picks: [['origin' => 'zz', 'quantity' => '1']])]));
    }

    public function test_average_cost_after_a_reinvestment(): void
    {
        $methods = [Replay::key('A', 'F') => LotMethod::Average];
        $result = self::replay([
            self::buy('f1', '2025-02-03', '10', 10000, security: 'F'),
            new Activity('r1', 'A', K::ReinvestedDividend, '2025-12-15', 'F', '0.5', 600),
            self::buy('f2', '2026-01-10', '9.5', 12000, security: 'F'),
            self::sell('s', '2026-03-01', '12', 18000, security: 'F'),
        ], $methods);

        // The pool: 20 shares, $226.00. The sale's basis: 226.00 x 12 / 20 = $135.60; the pool keeps $90.40.
        // Oldest shares first: all 10 of f1 (long), all 0.5 of r1, 1.5 of f2 (short).
        $this->assertSame([
            ['f1', '10.000000', 15000, 11300, 'long'],
            ['r1', '0.500000', 750, 565, 'short'],
            ['f2', '1.500000', 2250, 1695, 'short'],
        ], self::pieces($result));
        $this->assertSame(13560, array_sum(array_map(static fn (SalePiece $p): int => $p->basis->minor(), $result->pieces)));
        $this->assertSame([['f2', '8.000000', 9040]], self::open($result, 'A|F'));
    }

    public function test_average_cost_refuses_chosen_lots_and_an_unknown_basis(): void
    {
        $methods = [Replay::key('A', 'F') => LotMethod::Average];

        $this->assertRefused('A fund at average cost has no chosen lots', fn () => self::replay([self::buy('f1', '2025-02-03', '10', 10000, security: 'F'), self::sell('s', '2026-03-01', '1', 100, picks: [['origin' => 'f1', 'quantity' => '1']], security: 'F')], $methods));
        $this->assertRefused('needs every lot\'s basis', fn () => self::replay([new Activity('o', 'A', K::Opening, '2025-10-31', 'F', '5', basisUnknown: true, acquiredOn: '2024-01-01')], $methods));
    }

    public function test_a_reverse_split_with_a_dropped_fraction_keeps_basis_and_dates(): void
    {
        $result = self::replay([
            self::buy('a', '2026-01-05', '10.000015', 50000),
            new Activity('x', 'A', K::Split, '2026-07-20', 'S', ratioNew: 1, ratioOld: 10),
        ]);

        $this->assertSame([['a', '1.000001', 50000]], self::open($result, 'A|S'));
        $this->assertCount(1, $result->dropped);
        $this->assertSame(['x', 'a', '0.0000005'], [$result->dropped[0]['activity'], $result->dropped[0]['origin'], (string) $result->dropped[0]['dropped']->toScale(7)]);
        $this->assertSame('2026-01-05', $result->lots[0]->acquiredOn);
        $this->assertSame('10.000015', $result->lots[0]->quantityOriginal->toPlainString());
    }

    public function test_a_reverse_split_then_cash_in_lieu_from_the_earliest_lot(): void
    {
        // The fixture's PNWD: 250 and 125 shares, 1 for 10, the half share paid as $14.70.
        $result = self::replay([
            self::buy('a38', '2026-05-12', '250', 77500, 495),
            self::buy('a39', '2026-06-22', '125', 35625, 495),
            new Activity('a41', 'A', K::CashInLieu, '2026-07-20', 'S', '0.5', 1470),
            new Activity('a40', 'A', K::Split, '2026-07-20', 'S', ratioNew: 1, ratioOld: 10),
        ]);

        // The split comes first on its day, though entered after; the half share comes from a38.
        $this->assertSame([['a38', '0.500000', 1470, 1560, 'short']], self::pieces($result));
        $this->assertSame([['a38', '24.500000', 76435], ['a39', '12.500000', 36120]], self::open($result, 'A|S'));
        $this->assertSame([], $result->dropped);
    }

    public function test_a_split_ratio_of_zero_is_refused(): void
    {
        $this->assertRefused('A split needs a ratio of two whole numbers above zero', fn () => self::replay([self::buy('a', '2026-01-05', '10', 100), new Activity('x', 'A', K::Split, '2026-02-01', 'S', ratioNew: 0, ratioOld: 1)]));
    }

    public function test_a_symbol_change_dividend_interest_and_fee_move_no_lot(): void
    {
        $before = self::replay([self::buy('a', '2025-01-15', '20', 41000)]);
        $after = self::replay([
            self::buy('a', '2025-01-15', '20', 41000),
            new Activity('c', 'A', K::SymbolChange, '2026-08-03', 'S'),
            new Activity('d', 'A', K::Dividend, '2026-08-04', 'S', amountMinor: 1920),
            new Activity('i', 'A', K::Interest, '2026-09-30', amountMinor: 837),
            new Activity('f', 'A', K::Fee, '2026-01-30', amountMinor: 7500),
        ]);

        $this->assertSame(self::open($before, 'A|S'), self::open($after, 'A|S'));
        $this->assertSame([], $after->pieces);
        $this->assertCount(1, $after->lots);
    }

    public function test_unknown_basis_gives_basis_missing_pieces(): void
    {
        $result = self::replay([
            new Activity('o', 'A', K::Opening, '2025-10-31', 'S', '50', basisUnknown: true, acquiredOn: '2024-09-09'),
            self::sell('s', '2026-02-10', '20', 24040, 495),
        ]);

        $this->assertSame([['o', '20.000000', 23545, null, 'long']], self::pieces($result));
        $this->assertNull($result->pieces[0]->gain());
        $this->assertSame([['o', '30.000000', null]], self::open($result, 'A|S'));
        $this->assertTrue($result->lots[0]->basisUnknown);
    }

    public function test_a_network_fee_on_a_transfer_is_a_small_sale_and_not_added_to_what_arrives(): void
    {
        $result = self::replay([
            self::buy('b1', '2025-11-12', '0.02', 181394, security: 'BTC', account: 'X'),
            self::buy('b2', '2026-01-20', '0.08', 707520, security: 'BTC', account: 'X'),
            new Activity('out', 'X', K::TransferOut, '2026-08-20', 'BTC', '0.05', feeMinor: 114, otherAccountId: 'W', peerActivityId: 'in', feeQuantity: '0.000012'),
            new Activity('in', 'W', K::TransferIn, '2026-08-20', 'BTC', '0.049988', otherAccountId: 'X', peerActivityId: 'out'),
        ]);

        // The fee from the earliest lot: 1,813.94 x 0.000012 / 0.02 = 1.088364, so $1.09; proceeds $1.14.
        $this->assertSame([['b1', '0.00001200', 114, 109, 'short']], self::pieces($result));
        // What moves: the rest of b1 (0.019988, $1,812.85) and 0.03 of b2 (7,075.20 x 0.03 / 0.08 = $2,653.20), dates kept.
        $this->assertSame([['b1', '0.01998800', 181285], ['b2', '0.03000000', 265320]], self::open($result, 'W|BTC'));
        $this->assertSame([['b2', '0.05000000', 442200]], self::open($result, 'X|BTC'));
        $this->assertSame('2025-11-12', $result->openLots()['W|BTC'][0]->acquiredOn);
    }

    public function test_a_transfer_whose_fee_has_no_dollar_value_or_whose_halves_differ_is_refused(): void
    {
        $buy = self::buy('b1', '2025-11-12', '0.05', 450000, security: 'BTC', account: 'X');

        $this->assertRefused('The network fee needs a dollar value', fn () => self::replay([$buy,
            new Activity('out', 'X', K::TransferOut, '2026-08-20', 'BTC', '0.05', otherAccountId: 'W', peerActivityId: 'in', feeQuantity: '0.000012'),
            new Activity('in', 'W', K::TransferIn, '2026-08-20', 'BTC', '0.049988', otherAccountId: 'X', peerActivityId: 'out'),
        ]));
        $this->assertRefused('0.04 arrives, but 0.05000000 was sent less a fee of 0.00000000', fn () => self::replay([$buy,
            new Activity('out', 'X', K::TransferOut, '2026-08-20', 'BTC', '0.05', otherAccountId: 'W', peerActivityId: 'in'),
            new Activity('in', 'W', K::TransferIn, '2026-08-20', 'BTC', '0.04', otherAccountId: 'X', peerActivityId: 'out'),
        ]));
        $this->assertRefused('needs its other half', fn () => self::replay([$buy, new Activity('out', 'X', K::TransferOut, '2026-08-20', 'BTC', '0.05', otherAccountId: 'W')]));
    }

    public function test_coin_for_coin_is_a_sale_and_a_buy_at_its_dollar_value_and_needs_one(): void
    {
        $result = self::replay([
            self::buy('b1', '2025-11-12', '0.04', 362789, security: 'BTC', account: 'X'),
            new Activity('t', 'X', K::Trade, '2026-04-22', 'BTC', '0.02', 170240, 0, otherSecurityId: 'ETH', otherQuantity: '0.651234567890123456'),
        ]);

        $this->assertSame([['b1', '0.02000000', 170240, 181395, 'short']], self::pieces($result));
        $this->assertSame([['t', '0.651234567890123456', 170240]], self::open($result, 'X|ETH'));

        $this->assertRefused('Coin for coin needs a dollar value', fn () => self::replay([
            self::buy('b1', '2025-11-12', '0.04', 362789, security: 'BTC', account: 'X'),
            new Activity('t', 'X', K::Trade, '2026-04-22', 'BTC', '0.02', null, otherSecurityId: 'ETH', otherQuantity: '0.65'),
        ]));
    }

    public function test_received_coins_are_a_lot_at_their_value_and_listed_apart(): void
    {
        $result = self::replay([new Activity('r', 'X', K::Received, '2026-07-31', 'ETH', '0.001234567890123456', 321)]);

        $this->assertSame([['r', '0.001234567890123456', 321]], self::open($result, 'X|ETH'));
        $this->assertSame(['r'], array_map(static fn (Activity $a): string => $a->id, $result->received));
        $this->assertRefused('Received coins need their value when received', fn () => self::replay([new Activity('r', 'X', K::Received, '2026-07-31', 'ETH', '0.1')]));
    }

    public function test_the_order_on_one_day(): void
    {
        $day = '2026-06-01';
        $kinds = [K::Fee, K::TransferOut, K::CashInLieu, K::Sell, K::Trade, K::Received, K::ReinvestedDividend, K::Buy, K::Opening, K::TransferIn, K::SymbolChange, K::Split, K::Dividend, K::Interest];
        $activities = array_map(static fn (K $k): Activity => new Activity($k->value, 'A', $k, $day), $kinds);
        $activities[] = new Activity('earlier', 'A', K::Fee, '2026-05-31');

        $this->assertSame(
            ['earlier', 'split', 'symbol_change', 'transfer_in', 'opening', 'buy', 'reinvested_dividend', 'received', 'trade', 'sell', 'cash_in_lieu', 'transfer_out', 'fee', 'dividend', 'interest'],
            array_map(static fn (Activity $a): string => (string) $a->id, Replay::order($activities)),
        );
    }

    public function test_a_holdings_value_is_rounded_once_and_can_differ_from_its_lots_by_a_cent(): void
    {
        // The fixture's fund on October 31, 2026: two lots, $14.83.
        $result = self::replay([self::buy('a11', '2025-12-08', '56.305788', 72908), self::buy('a20', '2026-04-06', '108.89292', 141002)]);
        $lots = $result->openLots()['A|S'];
        $price = Price::of('14.83');

        $whole = HoldingValue::of($lots, 6, ['date' => '2026-10-31', 'price' => $price], '2026-10-31');
        $perLot = $price->valueOf($lots[0]->quantityOpen)->plus($price->valueOf($lots[1]->quantityOpen));

        $this->assertSame([244990, 244989], [$whole->value->minor(), $perLot->minor()]);
        $this->assertSame([31080, '14.5', false, null], [$whole->gain->minor(), $whole->gainPercent, $whole->oldPrice, $whole->label]);
    }

    public function test_a_holding_never_priced_or_with_basis_missing(): void
    {
        $priced = self::replay([self::buy('a06', '2025-01-15', '20', 41000)])->openLots()['A|S'];
        $never = HoldingValue::of($priced, 6, null, '2026-10-31');
        $this->assertSame([41000, 41000, 0, null, 'at cost (no price)'], [$never->value->minor(), $never->basisOpen->minor(), $never->gain->minor(), $never->gainPercent, $never->label]);

        $unknown = self::replay([new Activity('o', 'A', K::Opening, '2025-10-31', 'S', '50', basisUnknown: true, acquiredOn: '2024-09-09')])->openLots()['A|S'];
        $missing = HoldingValue::of($unknown, 6, ['date' => '2026-10-30', 'price' => Price::of('12')], '2026-10-31');
        $this->assertSame([60000, null, null, null, true], [$missing->value->minor(), $missing->basisOpen, $missing->gain, $missing->gainPercent, $missing->oldPrice]);
        $this->assertSame([0, 'basis missing and never priced'], [HoldingValue::of($unknown, 6, null, '2026-10-31')->value->minor(), HoldingValue::of($unknown, 6, null, '2026-10-31')->label]);
        $this->assertSame('-0.9', HoldingValue::percent(Money::ofMinor(-90), Money::ofMinor(10000)));
    }
}

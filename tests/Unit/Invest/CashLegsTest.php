<?php

namespace Tests\Unit\Invest;

use App\Invest\ActivityKind;
use App\Invest\CashLegs;
use App\Support\KeepException;
use Tests\TestCase;

/**
 * The cash each kind of activity makes (Keep 0.5, plan section C, decision
 * Y16), one kind at a time, worked by hand: the amount and its sign, what the
 * row says, its category, and whether it is a trade leg left out of spending.
 */
class CashLegsTest extends TestCase
{
    /** @param  array<string, mixed>  $columns */
    private static function legs(string $kind, array $columns = [], ?string $symbol = 'QRTZ'): array
    {
        $row = (object) ($columns + ['kind' => $kind, 'date' => '2026-10-13', 'amount_minor' => null, 'fee_minor' => null, 'memo' => null]);

        return array_map(static fn (array $leg): array => [$leg['own'], $leg['trade_leg'], $leg['amount'], $leg['payee'], $leg['category']], CashLegs::wanted($row, $symbol));
    }

    public function test_a_buy_is_money_out_of_its_cost_and_fee_as_a_trade_leg(): void
    {
        // 5 QRTZ at $61.40 = $307.00, and a $4.95 fee.
        $this->assertSame([[true, true, -31195, 'Buy QRTZ', null]], self::legs('buy', ['amount_minor' => 30700, 'fee_minor' => 495]));
    }

    public function test_a_sale_is_money_in_of_its_proceeds_less_the_fee_as_a_trade_leg(): void
    {
        $this->assertSame([[true, true, 117005, 'Sell QRTZ', null]], self::legs('sell', ['amount_minor' => 117500, 'fee_minor' => 495]));
        // Sold for nothing and no fee: zero, so sync() makes no row.
        $this->assertSame([[true, true, 0, 'Sell QRTZ', null]], self::legs('sell', ['amount_minor' => 0]));
        // A fee above the proceeds: money out, still a trade leg.
        $this->assertSame([[true, true, -495, 'Sell QRTZ', null]], self::legs('sell', ['amount_minor' => 0, 'fee_minor' => 495]));
    }

    public function test_a_reinvested_dividend_is_income_then_a_trade_leg_netting_to_zero(): void
    {
        $this->assertSame([
            [true, false, 1920, 'Dividend HLI (reinvested)', 'dividends'],
            [false, true, -1920, 'Reinvestment HLI', null],
        ], self::legs('reinvested_dividend', ['amount_minor' => 1920], 'HLI'));
    }

    public function test_cash_in_lieu_is_money_in_as_a_trade_leg(): void
    {
        $this->assertSame([[true, true, 1470, 'Cash in lieu PNWD', null]], self::legs('cash_in_lieu', ['amount_minor' => 1470], 'PNWD'));
    }

    public function test_dividends_interest_and_fees_are_income_and_spending_not_trade_legs(): void
    {
        $this->assertSame([[true, false, 369, 'Dividend HLI', 'dividends']], self::legs('dividend', ['amount_minor' => 369], 'HLI'));
        $this->assertSame([[true, false, 837, 'Interest on the cash', 'interest']], self::legs('interest', ['amount_minor' => 837, 'memo' => 'Interest on the cash'], null));
        $this->assertSame([[true, false, 837, 'Interest', 'interest']], self::legs('interest', ['amount_minor' => 837], null));
        $this->assertSame([[true, false, -7500, 'Account maintenance fee', 'chosen']], self::legs('fee', ['amount_minor' => 7500, 'memo' => 'Account maintenance fee'], null));
        $this->assertSame([[true, false, -1000, 'Fee QRTZ', 'chosen']], self::legs('fee', ['amount_minor' => 1000]));
    }

    public function test_the_kinds_that_move_no_cash(): void
    {
        foreach ([ActivityKind::Split, ActivityKind::SymbolChange, ActivityKind::TransferOut, ActivityKind::TransferIn, ActivityKind::Received, ActivityKind::Opening] as $kind) {
            $this->assertSame([], self::legs($kind->value, ['amount_minor' => 170240, 'fee_minor' => 114]), $kind->value);
        }

        // A trade with no fee, or a fee of zero (the fixture's ETH for BTC), makes no cash.
        $this->assertSame([], self::legs('trade', ['amount_minor' => 170240, 'fee_minor' => 0], 'BTC'));
        $this->assertSame([], self::legs('trade', ['amount_minor' => 170240], 'BTC'));
    }

    public function test_a_trades_fee_in_dollars_is_money_out_as_a_trade_leg(): void
    {
        // The owner's decision (plan step 8): a coin-for-coin trade's fee paid in dollars comes out of
        // the account's cash, so the cash is not overstated; the replay takes it off the sale's proceeds.
        $this->assertSame([[true, true, -250, 'Trade fee BTC', null]], self::legs('trade', ['amount_minor' => 170240, 'fee_minor' => 250], 'BTC'));
    }

    public function test_missing_or_minus_amounts_are_refused_in_words(): void
    {
        foreach ([['buy', []], ['dividend', ['amount_minor' => 0]], ['interest', ['amount_minor' => -5]], ['cash_in_lieu', []], ['buy', ['amount_minor' => 100, 'fee_minor' => -1]]] as [$kind, $columns]) {
            try {
                self::legs($kind, $columns);
                $this->fail("{$kind} was not refused.");
            } catch (KeepException $e) {
                $this->assertMatchesRegularExpression('/^(Buy|Dividend|Interest|Cash in lieu) on Oct 13, 2026 (needs|has a fee below zero)/', $e->getMessage());
            }
        }
    }
}

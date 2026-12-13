<?php

namespace Tests\Feature\Invest;

use App\Invest\ActivityKind;
use App\Invest\HoldingValue;
use App\Invest\Lot;
use App\Invest\Replay;
use App\Invest\ReplayResult;
use App\Invest\SalePiece;
use App\Invest\UnrealizedTotal;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5's replay (App\Invest\Replay) over the household's investments
 * (tests/Support/HouseholdInvest), against expected.json, which
 * expectations.php works out without Keep's code: every lot after every
 * activity, every sale piece with its term, the lots at the end, the 2025
 * and 2026 summaries, each holding's value at every month end (the whole
 * holding x the price, rounded once) and the unrealized gains on October 31,
 * 2026. Nothing is read from or written to a database here; LotsTableTest
 * runs the same activity through Keep's tables.
 */
class ReplayFixtureTest extends TestCase
{
    private static function replay(?string $through = null, ?\Closure $afterEach = null): ReplayResult
    {
        return (new Replay(InvestFixture::scales(), InvestFixture::methods()))->run(InvestFixture::activities($through), $afterEach);
    }

    /** @return list<array{origin: string, acquired: string, quantity_open: string, basis_open: int|null}> */
    private static function rows(array $lots): array
    {
        return array_map(static fn (Lot $lot): array => [
            'origin' => (string) $lot->originActivityId,
            'acquired' => $lot->acquiredOn,
            'quantity_open' => $lot->quantityOpen->toPlainString(),
            'basis_open' => $lot->basisOpen?->minor(),
        ], $lots);
    }

    public function test_the_lots_after_every_activity_are_the_fixtures(): void
    {
        $expected = InvestFixture::expected();
        $steps = [];
        foreach ($expected['steps'] as $step) {
            $steps[$step['activity']] = $step['lots_after'];
        }

        $seen = [];
        self::replay(null, function ($activity, Replay $replay) use ($steps, &$seen): void {
            if (! isset($steps[$activity->id])) {
                return;
            }

            $seen[] = $activity->id;

            foreach ($steps[$activity->id] as $key => $lots) {
                [$account, $symbol] = explode('|', $key);
                $this->assertSame($lots, self::rows($replay->openLots($account, $symbol)), "The lots of {$key} after {$activity->id}.");
            }
        });

        // Every step the fixture records was reached, in the fixture's order (the plan's order on one day).
        $this->assertSame(array_column($expected['steps'], 'activity'), $seen);
        $this->assertCount(40, $seen);
    }

    public function test_the_lots_at_the_end_and_the_counts(): void
    {
        $expected = InvestFixture::expected();
        $result = self::replay();
        $open = $result->openLots();

        foreach ($expected['lots_at_end'] as $key => $lots) {
            $this->assertSame($lots, self::rows($open[$key] ?? []), "The open lots of {$key} at the end.");
        }

        $this->assertSame([], array_diff(array_keys($open), array_keys($expected['lots_at_end'])));
        $this->assertCount($expected['counts']['lots_made'], $result->lots);
        $this->assertSame(26, count($result->lots));
        $this->assertSame($expected['counts']['lots_open_at_end'], array_sum(array_map('count', $open)));
        $this->assertSame($expected['split_dropped'], $result->dropped);
        $this->assertSame(['a27'], array_map(static fn ($a): string => $a->id, $result->received));
    }

    public function test_every_sale_piece_is_the_fixtures(): void
    {
        $expected = InvestFixture::expected();
        $ticks = InvestFixture::taxAdvantaged();
        $what = static fn (SalePiece $p): string => match ($p->saleKind) {
            ActivityKind::Sell => 'sale',
            ActivityKind::Trade => 'trade',
            ActivityKind::CashInLieu => 'cash in lieu',
            ActivityKind::TransferOut => 'network fee',
            default => $p->saleKind->value,
        };

        $pieces = array_map(static fn (SalePiece $p): array => [
            'sale' => (string) $p->saleActivityId, 'what' => $what($p), 'account' => (string) $p->accountId, 'symbol' => (string) $p->securityId,
            'origin' => (string) $p->originActivityId, 'quantity' => $p->quantity->toPlainString(), 'acquired' => $p->acquiredOn, 'sold' => $p->soldOn,
            'proceeds' => $p->proceeds->minor(), 'basis' => $p->basis?->minor(), 'gain' => $p->gain()?->minor(), 'term' => $p->term->value,
            'basis_missing' => $p->basis === null, 'tax_advantaged' => $ticks[(string) $p->accountId],
        ], self::replay()->pieces);

        $this->assertSame($expected['sale_pieces'], $pieces);
        $this->assertCount(13, $pieces);
    }

    public function test_the_2025_and_2026_summaries_from_the_pieces(): void
    {
        $expected = InvestFixture::expected();
        $ticks = InvestFixture::taxAdvantaged();
        $result = self::replay();

        foreach (['2025', '2026'] as $year) {
            $s = ['short' => ['proceeds' => 0, 'basis' => 0, 'gain' => 0, 'pieces' => 0], 'long' => ['proceeds' => 0, 'basis' => 0, 'gain' => 0, 'pieces' => 0], 'left_out_basis_missing' => 0, 'left_out_tax_advantaged' => 0];

            foreach ($result->pieces as $p) {
                if (! str_starts_with($p->soldOn, $year)) {
                    continue;
                }
                if ($ticks[(string) $p->accountId]) {
                    $s['left_out_tax_advantaged']++;

                    continue;
                }
                if ($p->basis === null) {
                    $s['left_out_basis_missing']++;

                    continue;
                }
                $s[$p->term->value]['proceeds'] += $p->proceeds->minor();
                $s[$p->term->value]['basis'] += $p->basis->minor();
                $s[$p->term->value]['gain'] += $p->gain()->minor();
                $s[$p->term->value]['pieces']++;
            }

            $e = $expected['summaries'][$year];
            $this->assertSame([$e['short'], $e['long'], $e['left_out_basis_missing'], $e['left_out_tax_advantaged']], [$s['short'], $s['long'], $s['left_out_basis_missing'], $s['left_out_tax_advantaged']], "The {$year} summary.");
        }
    }

    public function test_each_holdings_value_at_every_month_end_is_rounded_once(): void
    {
        $expected = InvestFixture::expected();
        $prices = InvestFixture::prices();
        $scales = InvestFixture::scales();
        $checked = 0;

        foreach ($expected['month_ends'] as $end) {
            $open = self::replay($end['date'])->openLots();

            foreach ($end['accounts'] as $account => $figures) {
                $total = 0;

                foreach ($figures['holdings'] as $symbol => $h) {
                    $v = HoldingValue::of($open[Replay::key($account, $symbol)] ?? [], $scales[$symbol], $prices->on($symbol, $end['date']), $end['date']);

                    $this->assertSame(
                        [$h['quantity'], $h['price'], $h['price_date'], $h['old_price'], $h['value'], $h['basis_open'], $h['label']],
                        [$v->quantity->toPlainString(), $v->price?->toPlainString(), $v->priceDate, $v->oldPrice, $v->value->minor(), $v->basisOpen?->minor(), $v->label],
                        "{$account} {$symbol} on {$end['date']}.",
                    );
                    $total += $v->value->minor();
                    $checked++;
                }

                $this->assertSame($figures['holdings_value'], $total, "{$account}'s holdings on {$end['date']}.");

                // No holding the fixture leaves out (one fully sold) still has lots here.
                foreach ($open as $key => $lots) {
                    [$a, $symbol] = explode('|', $key);
                    if ($a === $account) {
                        $this->assertArrayHasKey($symbol, $figures['holdings'], "{$key} on {$end['date']}.");
                    }
                }
            }
        }

        $this->assertGreaterThan(80, $checked);
    }

    public function test_the_unrealized_gains_on_october_31_2026(): void
    {
        $unrealized = InvestFixture::expected()['unrealized'];
        $prices = InvestFixture::prices();
        $scales = InvestFixture::scales();
        $open = self::replay($unrealized['date'])->openLots();
        $values = [];

        foreach ($unrealized['holdings'] as $h) {
            $v = HoldingValue::of($open[Replay::key($h['account'], $h['symbol'])], $scales[$h['symbol']], $prices->on($h['symbol'], $unrealized['date']), $unrealized['date']);
            $values[$h['account']][] = $v;

            $this->assertSame(
                [$h['quantity'], $h['value'], $h['basis_open'], $h['gain'], $h['gain_percent'], $h['label']],
                [$v->quantity->toPlainString(), $v->value->minor(), $v->basisOpen?->minor(), $v->gain?->minor(), $v->gainPercent, $v->label],
                "{$h['account']} {$h['symbol']}.",
            );
        }

        foreach ($unrealized['accounts'] as $account => $e) {
            $t = UnrealizedTotal::of($values[$account]);
            $this->assertSame([$e['value'], $e['basis_open'], $e['gain'], $e['gain_percent']], [$t->value->minor(), $t->basisOpen->minor(), $t->gain->minor(), $t->gainPercent], $account);
        }

        $total = UnrealizedTotal::of(array_merge(...array_values($values)));
        $this->assertSame([2715453, 2342859, 372594, '15.9'], [$total->value->minor(), $total->basisOpen->minor(), $total->gain->minor(), $total->gainPercent]);
        $this->assertSame(array_values($unrealized['total']), [$total->value->minor(), $total->basisOpen->minor(), $total->gain->minor(), $total->gainPercent]);
    }
}

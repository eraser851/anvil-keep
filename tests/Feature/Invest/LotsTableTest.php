<?php

namespace Tests\Feature\Invest;

use App\Invest\Lots;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * The derived tables (Keep 0.5, decision Y15) on whichever engine the suite
 * runs on: the household's investments written into Keep's tables
 * (accounts, securities, investment_activities, lot_picks, holding_methods),
 * App\Invest\Lots rebuilds lots and sale_pieces from them, and what is stored
 * is expected.json's to the cent and to the last decimal of quantity, the
 * 18-place ether included.
 */
class LotsTableTest extends TestCase
{
    use RunsOnEngines;

    public function test_the_stored_lots_and_sale_pieces_are_the_fixtures(): void
    {
        $ids = InvestFixture::insert();
        $expected = InvestFixture::expected();
        $activity = array_flip($ids['activities']);
        $account = array_flip($ids['accounts']);
        $security = array_flip($ids['securities']);

        app(Lots::class)->rebuild();

        $this->assertSame($expected['counts']['lots_made'], DB::table('lots')->count());
        $this->assertSame($expected['counts']['sale_pieces'], DB::table('sale_pieces')->count());

        // The open lots, by holding, first in, first out (by acquired date, then the order made).
        $open = [];
        foreach (DB::table('lots')->orderBy('acquired_on')->orderBy('id')->get() as $lot) {
            if (preg_match('/^0\.?0*$/', (string) $lot->quantity_open) === 1) {
                continue;
            }
            $open[$account[(int) $lot->account_id].'|'.$security[(int) $lot->security_id]][] = [
                'origin' => $activity[(int) $lot->origin_activity_id],
                'acquired' => substr((string) $lot->acquired_on, 0, 10),
                'quantity_open' => (string) $lot->quantity_open,
                'basis_open' => $lot->basis_open_minor === null ? null : (int) $lot->basis_open_minor,
            ];
        }

        $wanted = array_filter($expected['lots_at_end']);
        ksort($wanted);
        ksort($open);
        $this->assertSame($wanted, $open);
        $this->assertCount(20, array_merge(...array_values($open)));

        $pieces = DB::table('sale_pieces')->orderBy('id')->get()->map(static fn (object $p): array => [
            $activity[(int) $p->sale_activity_id], $activity[(int) $p->origin_activity_id], (string) $p->quantity, (int) $p->proceeds_minor,
            $p->basis_minor === null ? null : (int) $p->basis_minor, substr((string) $p->acquired_on, 0, 10), substr((string) $p->sold_on, 0, 10), (string) $p->term,
        ])->all();

        $this->assertSame(array_map(static fn (array $p): array => [$p['sale'], $p['origin'], $p['quantity'], $p['proceeds'], $p['basis'], $p['acquired'], $p['sold'], $p['term']], $expected['sale_pieces']), $pieces);
    }

    public function test_an_18_place_quantity_comes_back_exactly_from_the_tables(): void
    {
        $ids = InvestFixture::insert();
        app(Lots::class)->rebuild();

        $eth = DB::table('lots')->where('security_id', $ids['securities']['ETH'])->orderBy('id')->pluck('quantity_open')->map(static fn (mixed $q): string => (string) $q)->all();

        // The trade's 0.651234567890123456 and the staking reward's 0.001234567890123456: every digit kept, as text.
        $this->assertSame(['0.651234567890123456', '0.001234567890123456'], $eth);
        $this->assertSame('0.651234567890123456', (string) DB::table('investment_activities')->where('id', $ids['activities']['a21'])->value('other_quantity'));
    }

    public function test_a_rebuild_writes_the_same_rows_again_and_a_replay_writes_nothing(): void
    {
        InvestFixture::insert();
        $lots = app(Lots::class);
        $lots->rebuild();
        $first = [DB::table('lots')->orderBy('id')->get(['account_id', 'security_id', 'origin_activity_id', 'acquired_on', 'quantity_original', 'quantity_open', 'basis_original_minor', 'basis_open_minor', 'basis_unknown'])->toArray(), DB::table('sale_pieces')->count()];

        $lots->rebuild();
        $second = [DB::table('lots')->orderBy('id')->get(['account_id', 'security_id', 'origin_activity_id', 'acquired_on', 'quantity_original', 'quantity_open', 'basis_original_minor', 'basis_open_minor', 'basis_unknown'])->toArray(), DB::table('sale_pieces')->count()];

        $this->assertEquals($first, $second);

        DB::table('sale_pieces')->delete();
        $result = $lots->replay();
        $this->assertCount(13, $result->pieces);
        $this->assertSame(0, DB::table('sale_pieces')->count());
    }

    public function test_deleting_an_activity_deletes_the_lots_and_pieces_it_made(): void
    {
        $ids = InvestFixture::insert();
        app(Lots::class)->rebuild();

        // The IRA's sale (a26), then its buy (a10): their pieces and lots go with them.
        DB::table('investment_activities')->where('id', $ids['activities']['a26'])->delete();
        $this->assertSame(12, DB::table('sale_pieces')->count());

        DB::table('investment_activities')->where('id', $ids['activities']['a10'])->delete();
        $this->assertSame(0, DB::table('lots')->where('account_id', $ids['accounts']['ira'])->count());
    }
}

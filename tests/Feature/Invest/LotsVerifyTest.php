<?php

namespace Tests\Feature\Invest;

use App\Invest\Lots;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 13 (plan section D, decision Y15; "Done when": keep:lots:verify
 * passes on the fixture): the command replays every stored activity and
 * compares what it works out with the lots and sale_pieces tables, row by row,
 * quantities as the exact text stored. It changes nothing. After a restore it
 * is run by BackupAndExportTest.
 */
class LotsVerifyTest extends TestCase
{
    use RunsOnEngines;

    /** @return array{0: int, 1: string} */
    private function verify(): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call('keep:lots:verify', [], $output);

        return [$exit, $output->fetch()];
    }

    public function test_the_fixtures_lots_and_pieces_pass(): void
    {
        InvestFixture::insert();
        app(Lots::class)->rebuild();
        $expected = InvestFixture::expected()['counts'];

        [$exit, $output] = $this->verify();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("Lots: {$expected['lots_made']} stored, {$expected['lots_made']} worked out again; the same.", $output);
        $this->assertStringContainsString("Sale pieces: {$expected['sale_pieces']} stored, {$expected['sale_pieces']} worked out again; the same.", $output);
        $this->assertStringContainsString('The lots and sale pieces match the activity. Nothing was changed.', $output);
    }

    public function test_nothing_at_all_passes(): void
    {
        [$exit, $output] = $this->verify();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Lots: 0 stored, 0 worked out again; the same.', $output);
    }

    public function test_a_lot_changed_by_hand_a_piece_gone_and_an_extra_lot_are_each_listed(): void
    {
        $ids = InvestFixture::insert();
        app(Lots::class)->rebuild();
        $before = DB::table('lots')->orderBy('id')->get()->map(static fn (object $r): array => (array) $r)->all();

        // One digit off at the 18th place of the ether still differs: quantities are compared exactly.
        $eth = DB::table('lots')->where('security_id', $ids['securities']['ETH'])->orderBy('id')->get()->first(static fn (object $l): bool => preg_match('/^0\.?0*$/', (string) $l->quantity_open) !== 1);
        DB::table('lots')->where('id', $eth->id)->update(['quantity_open' => substr((string) $eth->quantity_open, 0, -1).'7']);
        $piece = DB::table('sale_pieces')->orderBy('id')->first();
        DB::table('sale_pieces')->where('id', $piece->id)->delete();

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Lots: 26 stored, 26 worked out again; they differ.', $output);
        $this->assertStringContainsString('Sale pieces: 12 stored, 13 worked out again; they differ.', $output);
        $this->assertStringContainsString('  Worked out but not stored: lot of account '.$eth->account_id.', security '.$eth->security_id.', from activity '.$eth->origin_activity_id, $output);
        $this->assertStringContainsString(', '.$eth->quantity_open.' open,', $output);
        $this->assertStringContainsString('  Stored but not worked out: lot of account '.$eth->account_id.', security '.$eth->security_id, $output);
        $this->assertStringContainsString(', '.substr((string) $eth->quantity_open, 0, -1).'7 open,', $output);
        $this->assertStringContainsString('  Worked out but not stored: sale piece of activity '.$piece->sale_activity_id.' from activity '.$piece->origin_activity_id, $output);
        $this->assertStringContainsString("The lots and sale pieces don't match the activity. Nothing was changed", $output);

        // It changed nothing; a rebuild puts the tables back.
        $this->assertSame(12, DB::table('sale_pieces')->count());
        app(Lots::class)->rebuild();
        $this->assertSame(0, $this->verify()[0]);
        $this->assertCount(count($before), DB::table('lots')->get());
    }

    public function test_activity_the_replay_refuses_fails_with_the_reason(): void
    {
        $ids = InvestFixture::insert();
        app(Lots::class)->rebuild();
        // Written straight into the table, past the service that would refuse it: a sale of more than is held.
        DB::table('investment_activities')->insert([
            'account_id' => $ids['accounts']['brk'], 'security_id' => $ids['securities']['QRTZ'], 'kind' => 'sell', 'date' => '2026-10-30',
            'quantity' => '9999.000000', 'amount_minor' => 100, 'fee_minor' => 0, 'basis_unknown' => false, 'created_at' => '2026-10-30 09:00:00', 'updated_at' => '2026-10-30 09:00:00',
        ]);

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString("The stored activity can't be replayed: ", $output);
        $this->assertStringContainsString('Nothing was changed.', $output);
        $this->assertSame(26, DB::table('lots')->count());
    }
}

<?php

namespace Tests\Feature\Invest;

use App\Invest\Lot;
use App\Invest\Lots;
use App\Invest\ReplayResult;
use App\Invest\SalePiece;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 13 (step 12's decision (sss)): the net-worth report and a
 * holding's month-end values now take every day from one replay
 * (Lots::openOnEach()) instead of one replay a day (Lots::openOn()). Every
 * lot, piece, dropped fraction and received coin is the same, day by day,
 * from the day before the fixture's first activity to the day after its
 * last, and with a transfer whose halves are on different days.
 */
class OpenOnEachTest extends TestCase
{
    use RunsOnEngines;

    /** @return array<string, mixed> everything a replay result holds, as plain values */
    private static function plain(ReplayResult $result): array
    {
        return [
            'lots' => array_map(static fn (Lot $l): array => [
                $l->accountId, $l->securityId, $l->originActivityId, $l->acquiredOn, $l->quantityOriginal->toPlainString(), $l->quantityOpen->toPlainString(),
                $l->basisOriginal?->minor(), $l->basisOpen?->minor(), $l->basisUnknown, $l->sequence,
            ], $result->lots),
            'open' => array_map(static fn (array $lots): array => array_map(static fn (Lot $l): int => $l->sequence, $lots), $result->openLots()),
            'pieces' => array_map(static fn (SalePiece $p): array => [
                $p->saleActivityId, $p->originActivityId, $p->quantity->toPlainString(), $p->proceeds->minor(), $p->basis?->minor(), $p->acquiredOn, $p->soldOn, $p->term->value,
            ], $result->pieces),
            'dropped' => array_map(static fn (array $d): array => [$d['activity'], $d['origin'], (string) $d['dropped']], $result->dropped),
            'received' => array_map(static fn ($a): int|string => $a->id, $result->received),
        ];
    }

    /** @return list<string> every day from the day before the first activity to the day after the last */
    private static function days(): array
    {
        $first = CarbonImmutable::parse((string) DB::table('investment_activities')->min('date'))->subDay();
        $last = CarbonImmutable::parse((string) DB::table('investment_activities')->max('date'))->addDay();
        $days = [];

        for ($d = $first; $d <= $last; $d = $d->addDay()) {
            $days[] = $d->format('Y-m-d');
        }

        return $days;
    }

    private function assertTheSameEveryDay(): int
    {
        $lots = app(Lots::class);
        $days = self::days();
        // In an order of their own, and one day twice: the answer is by day, as given.
        $asked = [...array_reverse($days), $days[10]];
        $each = $lots->openOnEach($asked);

        $this->assertSame(array_values(array_unique($asked)), array_keys($each));

        foreach ($days as $day) {
            $this->assertSame(self::plain($lots->openOn($day)), self::plain($each[$day]), "The lots on {$day}");
        }

        return count($days);
    }

    public function test_every_day_of_the_fixture_is_the_same_from_one_replay(): void
    {
        InvestFixture::insert();

        $this->assertGreaterThan(300, $this->assertTheSameEveryDay());
        $this->assertSame([], app(Lots::class)->openOnEach([]));
    }

    public function test_a_transfer_whose_halves_are_on_different_days_is_the_same_too(): void
    {
        $ids = InvestFixture::insert();
        // The wallet's half arrives two days after the exchange's half leaves.
        $in = DB::table('investment_activities')->where('kind', 'transfer_in')->where('account_id', $ids['accounts']['wal'])->orderBy('id')->first();
        $this->assertNotNull($in);
        DB::table('investment_activities')->where('id', $in->id)->update(['date' => CarbonImmutable::parse((string) $in->date)->addDays(2)->format('Y-m-d')]);

        $this->assertTheSameEveryDay();
    }

    public function test_with_no_activity_every_day_holds_nothing(): void
    {
        $each = app(Lots::class)->openOnEach(['2026-10-31', '2025-11-30']);

        $this->assertSame(['2026-10-31', '2025-11-30'], array_keys($each));
        $this->assertSame([], $each['2026-10-31']->lots);
        $this->assertSame([], $each['2025-11-30']->openLots());
    }
}

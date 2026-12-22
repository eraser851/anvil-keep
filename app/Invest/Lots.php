<?php

namespace App\Invest;

use App\Money\Quantity;
use App\Support\KeepException;
use App\Support\Saving;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;

/**
 * The derived lots and sale pieces (Keep 0.5, decision Y15): read every
 * stored activity with its picks, the securities' scales and the lot methods,
 * replay them (App\Invest\Replay), and write the lots and sale_pieces tables
 * again in one database transaction. Nothing else writes those tables.
 *
 * 0.5 replays everything on each rebuild; a household's activity is small
 * (the plan's timing test is extended with five years of it before release).
 * Replaying from the earliest changed date only is left for when it is needed.
 */
final class Lots
{
    /** Work the lots and sale pieces out again from the activity, and store them. */
    public function rebuild(): ReplayResult
    {
        return Saving::run(function (): ReplayResult {
            $result = $this->replay();

            DB::table('sale_pieces')->delete();
            DB::table('lots')->delete();

            foreach (array_chunk($result->lots, 50) as $chunk) {
                DB::table('lots')->insert(array_map(static fn (Lot $lot): array => [
                    'account_id' => $lot->accountId,
                    'security_id' => $lot->securityId,
                    'origin_activity_id' => $lot->originActivityId,
                    'acquired_on' => $lot->acquiredOn,
                    'quantity_original' => $lot->quantityOriginal->toPlainString(),
                    'quantity_open' => $lot->quantityOpen->toPlainString(),
                    'basis_original_minor' => $lot->basisOriginal?->minor(),
                    'basis_open_minor' => $lot->basisOpen?->minor(),
                    'basis_unknown' => $lot->basisUnknown,
                ], $chunk));
            }

            foreach (array_chunk($result->pieces, 50) as $chunk) {
                DB::table('sale_pieces')->insert(array_map(static fn (SalePiece $piece): array => [
                    'sale_activity_id' => $piece->saleActivityId,
                    'origin_activity_id' => $piece->originActivityId,
                    'quantity' => $piece->quantity->toPlainString(),
                    'proceeds_minor' => $piece->proceeds->minor(),
                    'basis_minor' => $piece->basis?->minor(),
                    'acquired_on' => $piece->acquiredOn,
                    'sold_on' => $piece->soldOn,
                    'term' => $piece->term->value,
                ], $chunk));
            }

            return $result;
        });
    }

    /** Replay the stored activity without writing anything (what keep:lots:verify compares with). */
    public function replay(): ReplayResult
    {
        return $this->replayer()->run($this->activities());
    }

    /**
     * What each split dropped (plan section D: a part below the security's
     * decimal places is cut from each lot and listed), added up over the lots,
     * exactly, in units after the split: by the split's activity id, only the
     * splits that dropped anything. From a replay of the stored activity;
     * nothing is written, and nothing is listed if the replay refuses (stored
     * activity never is refused).
     *
     * @return array<int, BigRational>
     */
    public function droppedBySplit(): array
    {
        try {
            $result = $this->replay();
        } catch (KeepException) {
            return [];
        }

        $totals = [];

        foreach ($result->dropped as $entry) {
            $id = (int) $entry['activity'];
            $totals[$id] = isset($totals[$id]) ? $totals[$id]->plus($entry['dropped']) : $entry['dropped'];
        }

        return $totals;
    }

    /**
     * Compare the stored lots and sale pieces with a replay of the stored
     * activity (plan section D, keep:lots:verify; Keep 0.5 step 13). Nothing
     * is written. Each row is compared whole, its quantities as the exact text
     * stored; the order of the rows doesn't matter. A replay the activity
     * can't make (KeepException) is thrown to the caller.
     *
     * @return array{lots: array{stored: int, worked: int, missing: list<string>, extra: list<string>}, pieces: array{stored: int, worked: int, missing: list<string>, extra: list<string>}}
     */
    public function verify(): array
    {
        $result = $this->replay();

        $lotRow = static fn (mixed $account, mixed $security, mixed $origin, string $acquired, string $original, string $open, mixed $basisOriginal, mixed $basisOpen, bool $unknown): string => sprintf(
            'lot of account %d, security %d, from activity %d, acquired %s: %s bought, %s open, basis %s bought, %s open%s',
            (int) $account, (int) $security, (int) $origin, $acquired, $original, $open,
            $basisOriginal === null ? 'unknown' : (string) (int) $basisOriginal, $basisOpen === null ? 'unknown' : (string) (int) $basisOpen, $unknown ? ' (basis unknown)' : '',
        );
        $pieceRow = static fn (mixed $sale, mixed $origin, string $quantity, mixed $proceeds, mixed $basis, string $acquired, string $sold, string $term): string => sprintf(
            'sale piece of activity %d from activity %d: %s, proceeds %d, basis %s, acquired %s, sold %s, %s term',
            (int) $sale, (int) $origin, $quantity, (int) $proceeds, $basis === null ? 'missing' : (string) (int) $basis, $acquired, $sold, $term,
        );

        $storedLots = DB::table('lots')->orderBy('id')->get()->map(static fn (object $r): string => $lotRow(
            $r->account_id, $r->security_id, $r->origin_activity_id, substr((string) $r->acquired_on, 0, 10), (string) $r->quantity_original, (string) $r->quantity_open,
            $r->basis_original_minor, $r->basis_open_minor, (bool) $r->basis_unknown,
        ))->all();
        $workedLots = array_map(static fn (Lot $l): string => $lotRow(
            $l->accountId, $l->securityId, $l->originActivityId, $l->acquiredOn, $l->quantityOriginal->toPlainString(), $l->quantityOpen->toPlainString(),
            $l->basisOriginal?->minor(), $l->basisOpen?->minor(), $l->basisUnknown,
        ), $result->lots);

        $storedPieces = DB::table('sale_pieces')->orderBy('id')->get()->map(static fn (object $r): string => $pieceRow(
            $r->sale_activity_id, $r->origin_activity_id, (string) $r->quantity, $r->proceeds_minor, $r->basis_minor,
            substr((string) $r->acquired_on, 0, 10), substr((string) $r->sold_on, 0, 10), (string) $r->term,
        ))->all();
        $workedPieces = array_map(static fn (SalePiece $p): string => $pieceRow(
            $p->saleActivityId, $p->originActivityId, $p->quantity->toPlainString(), $p->proceeds->minor(), $p->basis?->minor(), $p->acquiredOn, $p->soldOn, $p->term->value,
        ), $result->pieces);

        return [
            'lots' => self::compare($storedLots, $workedLots),
            'pieces' => self::compare($storedPieces, $workedPieces),
        ];
    }

    /**
     * Two lists of rows compared as lists that may repeat a row: what the
     * replay works out that the table lacks, and what the table has that the
     * replay doesn't.
     *
     * @param  list<string>  $stored
     * @param  list<string>  $worked
     * @return array{stored: int, worked: int, missing: list<string>, extra: list<string>}
     */
    private static function compare(array $stored, array $worked): array
    {
        $left = array_count_values($stored);
        $missing = [];

        foreach ($worked as $row) {
            if (($left[$row] ?? 0) > 0) {
                $left[$row]--;
            } else {
                $missing[] = $row;
            }
        }

        $extra = [];
        foreach ($left as $row => $count) {
            for ($i = 0; $i < $count; $i++) {
                $extra[] = (string) $row;
            }
        }

        return ['stored' => count($stored), 'worked' => count($worked), 'missing' => $missing, 'extra' => $extra];
    }

    /**
     * The lots as they stand just before an activity, as the replay takes
     * activities in order (plan section C's order on one day): the stored
     * activities that come before it, worked out without writing anything. The
     * activity is a stand-in: a new one is placed after those entered before
     * it; one being changed ($replacing, its id) keeps its place.
     *
     * Used by the activity form (plan step 8): "Held on Aug 14: 160.790692",
     * and the lots a sale can be chosen from.
     */
    public function before(Activity $standIn, ?int $replacing = null): Replay
    {
        $activities = [];
        $placed = false;

        foreach ($this->activities() as $activity) {
            if ($replacing !== null && (int) $activity->id === $replacing) {
                $activities[] = $standIn;
                $placed = true;

                continue;
            }

            $activities[] = $activity;
        }

        if (! $placed) {
            $activities[] = $standIn;
        }

        $byId = [];
        foreach ($activities as $activity) {
            $byId[(string) $activity->id] = $activity;
        }

        $earlier = [];
        foreach (Replay::order($activities) as $activity) {
            if ($activity === $standIn) {
                break;
            }

            $earlier[(string) $activity->id] = true;
        }

        // A transfer's half that comes before brings its other half: the replay works a transfer out at its first half.
        foreach (array_keys($earlier) as $id) {
            $peer = $byId[$id]->peerActivityId;

            if ($peer !== null && isset($byId[(string) $peer]) && $byId[(string) $peer] !== $standIn) {
                $earlier[(string) $peer] = true;
            }
        }

        $replay = $this->replayer();
        $replay->run(array_values(array_filter($activities, static fn (Activity $a): bool => $a !== $standIn && isset($earlier[(string) $a->id]))));

        return $replay;
    }

    /**
     * What an account holds at the end of a day, by security id: the open
     * lots' quantities added up exactly, from the stored activities dated on
     * or before it (a transfer's other half comes with it, as the replay works
     * a transfer out at its first half). Securities it holds none of are left
     * out. Used by the positions file's check (plan section F).
     *
     * @return array<int, Quantity>
     */
    public function heldOn(int $accountId, string $date): array
    {
        $result = $this->openOn($date);
        $scales = DB::table('securities')->pluck('scale', 'id')->map(static fn (mixed $scale): int => (int) $scale)->all();
        $held = [];

        foreach ($result->openLots() as $lots) {
            $first = $lots[0];

            if ((int) $first->accountId !== $accountId) {
                continue;
            }

            $quantity = Quantity::sum(array_map(static fn (Lot $lot): Quantity => $lot->quantityOpen, $lots), $scales[(int) $first->securityId] ?? $first->quantityOpen->scale());

            if ($quantity->isPositive()) {
                $held[(int) $first->securityId] = $quantity;
            }
        }

        return $held;
    }

    /**
     * The replay of the stored activities dated on or before a day (a
     * transfer's other half comes with it, as the replay works a transfer out
     * at its first half): the lots as they stood at the end of that day, and
     * the sale pieces made by then. Nothing is written. Used by heldOn() and
     * by the holdings on a day (App\Invest\Holdings, plan step 11).
     */
    public function openOn(string $date): ReplayResult
    {
        $all = $this->activities();
        $byId = [];
        foreach ($all as $activity) {
            $byId[(string) $activity->id] = $activity;
        }

        $through = [];
        foreach ($all as $activity) {
            if ($activity->date <= $date) {
                $through[(string) $activity->id] = true;

                if ($activity->peerActivityId !== null && isset($byId[(string) $activity->peerActivityId])) {
                    $through[(string) $activity->peerActivityId] = true;
                }
            }
        }

        return $this->replayer()->run(array_values(array_filter($all, static fn (Activity $a): bool => isset($through[(string) $a->id]))));
    }

    /**
     * openOn() for several days at once, from one replay (Keep 0.5, step 13;
     * step 12's decision (sss)): the lots as they stood at the end of each day,
     * taken as the replay passes it. The same results as openOn() day by day:
     * a replay of the activities dated on or before a day (with a transfer's
     * other half) is the full replay stopped after the last of them, as the
     * replay works a transfer out at its first half. Should a later activity
     * be refused (stored activity never is), each day is worked out on its own
     * as openOn() does.
     *
     * Used for the net-worth report's month ends (HoldingsValue::byAccountOn())
     * and a holding's month-end values (HoldingDetail).
     *
     * @param  list<string>  $dates  YYYY-MM-DD, in any order
     * @return array<string, ReplayResult> by day, in the order given
     */
    public function openOnEach(array $dates): array
    {
        $wanted = array_values(array_unique($dates));
        sort($wanted);
        $all = $this->activities();
        $ordered = Replay::order($all);
        $n = count($ordered);
        $out = [];
        $i = 0;

        // Days before the first activity: nothing held yet.
        while ($i < count($wanted) && ($n === 0 || $wanted[$i] < $ordered[0]->date)) {
            $out[$wanted[$i++]] = new ReplayResult([], [], [], []);
        }

        if ($i < count($wanted)) {
            $k = 0;

            try {
                $this->replayer()->run($all, function (Activity $activity, Replay $replay) use (&$k, &$i, &$out, $ordered, $wanted, $n): void {
                    $k++;
                    $next = $k < $n ? $ordered[$k]->date : null;

                    // After the day's last activity, before the next day's first.
                    while ($i < count($wanted) && ($next === null || $wanted[$i] < $next)) {
                        $out[$wanted[$i++]] = $replay->result();
                    }
                });
            } catch (KeepException) {
                $out = [];
                foreach ($wanted as $date) {
                    $out[$date] = $this->openOn($date);
                }
            }
        }

        $results = [];
        foreach ($dates as $date) {
            $results[$date] = $out[$date];
        }

        return $results;
    }

    /**
     * The stored activities with their chosen lots, in the order entered, as
     * the replay reads them.
     *
     * @return list<Activity>
     */
    public function activities(): array
    {
        $picks = [];
        foreach (DB::table('lot_picks')->orderBy('id')->get() as $row) {
            $picks[(int) $row->sale_activity_id][] = ['origin' => (int) $row->origin_activity_id, 'quantity' => (string) $row->quantity];
        }

        $activities = DB::table('investment_activities')->orderBy('id')->get()->map(static fn (object $row): Activity => new Activity(
            id: (int) $row->id,
            accountId: (int) $row->account_id,
            kind: ActivityKind::from((string) $row->kind),
            date: substr((string) $row->date, 0, 10),
            securityId: $row->security_id === null ? null : (int) $row->security_id,
            quantity: $row->quantity === null ? null : (string) $row->quantity,
            amountMinor: $row->amount_minor === null ? null : (int) $row->amount_minor,
            feeMinor: $row->fee_minor === null ? null : (int) $row->fee_minor,
            basisMinor: $row->basis_minor === null ? null : (int) $row->basis_minor,
            basisUnknown: (bool) $row->basis_unknown,
            acquiredOn: $row->acquired_on === null ? null : substr((string) $row->acquired_on, 0, 10),
            ratioNew: $row->ratio_new === null ? null : (int) $row->ratio_new,
            ratioOld: $row->ratio_old === null ? null : (int) $row->ratio_old,
            otherAccountId: $row->other_account_id === null ? null : (int) $row->other_account_id,
            peerActivityId: $row->peer_activity_id === null ? null : (int) $row->peer_activity_id,
            otherSecurityId: $row->other_security_id === null ? null : (int) $row->other_security_id,
            otherQuantity: $row->other_quantity === null ? null : (string) $row->other_quantity,
            feeQuantity: $row->fee_quantity === null ? null : (string) $row->fee_quantity,
            picks: $picks[(int) $row->id] ?? null,
        ))->all();

        return $activities;
    }

    /** A replay with the stored securities' scales and the holdings' lot methods. */
    public function replayer(): Replay
    {
        $scales = DB::table('securities')->pluck('scale', 'id')->map(static fn (mixed $scale): int => (int) $scale)->all();

        $methods = [];
        foreach (DB::table('holding_methods')->get() as $row) {
            $methods[Replay::key((int) $row->account_id, (int) $row->security_id)] = LotMethod::from((string) $row->method);
        }

        return new Replay($scales, $methods);
    }
}

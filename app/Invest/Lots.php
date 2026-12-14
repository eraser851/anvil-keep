<?php

namespace App\Invest;

use App\Money\Quantity;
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
        return DB::transaction(function (): ReplayResult {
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

    /** Replay the stored activity without writing anything (what keep:lots:verify will compare with). */
    public function replay(): ReplayResult
    {
        return $this->replayer()->run($this->activities());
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

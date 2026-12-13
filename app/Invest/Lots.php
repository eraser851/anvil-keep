<?php

namespace App\Invest;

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
        $scales = DB::table('securities')->pluck('scale', 'id')->map(static fn (mixed $scale): int => (int) $scale)->all();

        $methods = [];
        foreach (DB::table('holding_methods')->get() as $row) {
            $methods[Replay::key((int) $row->account_id, (int) $row->security_id)] = LotMethod::from((string) $row->method);
        }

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

        return (new Replay($scales, $methods))->run($activities);
    }
}

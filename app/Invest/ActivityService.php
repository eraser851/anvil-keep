<?php

namespace App\Invest;

use Anvil\Core\Clock;
use App\History\History;
use App\Money\Price;
use App\Money\Quantity;
use App\Support\KeepException;
use Illuminate\Support\Facades\DB;

/**
 * Adding, changing and removing investment activities (Keep 0.5, plan
 * sections C and D), the one way they are written, so an activity, its cash
 * (App\Invest\CashLegs) and the lots worked out from it (App\Invest\Lots)
 * never part company. Each change happens in one database transaction:
 *
 * 1. the activity's row (and a sale's chosen lots) is written;
 * 2. the lots and sale pieces are worked out again from all the activity
 *    (App\Invest\Lots::rebuild()); when the replay refuses (selling more than
 *    is held, chosen lots that don't add up, a transfer's network fee without
 *    a dollar value...) nothing is kept and the reason is given in words;
 * 3. its cash rows are made, changed or deleted to match (CashLegs::sync()).
 *
 * Fields are the columns of investment_activities, as given: quantities as
 * plain decimal text, stored at the security's scale (a quantity with more
 * places than its security has is refused), money in whole cents, always a
 * plus amount. The screens that fill them in come in a later step (plan step
 * 8); 0.5's importers will write through here too.
 *
 * The two halves of a transfer between your own accounts are added together
 * (addTransfer()), each naming the other, and are removed together.
 */
final class ActivityService
{
    /** The columns a caller may set. */
    private const FIELDS = [
        'account_id', 'security_id', 'kind', 'date', 'acquired_on', 'quantity', 'price', 'amount_minor', 'fee_minor', 'basis_minor',
        'basis_unknown', 'ratio_new', 'ratio_old', 'other_account_id', 'other_security_id', 'other_quantity', 'fee_quantity',
        'old_symbol', 'new_symbol', 'old_name', 'new_name', 'import_id', 'import_line', 'external_id', 'memo',
    ];

    public function __construct(
        private readonly Lots $lots,
        private readonly CashLegs $cash,
    ) {}

    /**
     * Add an activity. $picks are a sale's chosen lots, in the order given:
     * each the id of the activity that made the lot and the quantity taken.
     * $categoryId is a stand-alone fee's category.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{origin: int, quantity: string}>|null  $picks
     */
    public function add(array $fields, ?array $picks = null, ?int $categoryId = null): int
    {
        if (in_array($fields['kind'] ?? null, [ActivityKind::TransferOut->value, ActivityKind::TransferIn->value, ActivityKind::TransferOut, ActivityKind::TransferIn], true)) {
            throw new KeepException('A transfer between your own accounts is added with both its halves together.');
        }

        return DB::transaction(function () use ($fields, $picks, $categoryId): int {
            $id = $this->insert($fields);
            $this->setPicks($id, $picks);
            $this->lots->rebuild();
            $this->cash->sync($id, $categoryId);

            return $id;
        });
    }

    /**
     * Add the two halves of a transfer between your own accounts: what left
     * one account and what arrived in the other (its fee, for a coin, on the
     * half that left).
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $in
     * @return array{0: int, 1: int} the ids of the half out and the half in
     */
    public function addTransfer(array $out, array $in): array
    {
        return DB::transaction(function () use ($out, $in): array {
            $outId = $this->insert(['kind' => ActivityKind::TransferOut->value] + $out + ['other_account_id' => $in['account_id'] ?? null]);
            $inId = $this->insert(['kind' => ActivityKind::TransferIn->value] + $in + ['other_account_id' => $out['account_id'] ?? null]);
            DB::table('investment_activities')->where('id', $outId)->update(['peer_activity_id' => $inId]);
            DB::table('investment_activities')->where('id', $inId)->update(['peer_activity_id' => $outId]);
            $this->lots->rebuild();

            return [$outId, $inId];
        });
    }

    /**
     * Change an activity. Only the fields given change. $picks, when given,
     * replace a sale's chosen lots (an empty list removes them: first in,
     * first out). $categoryId, when given, is a stand-alone fee's new category.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{origin: int, quantity: string}>|null  $picks
     */
    public function change(int $id, array $fields, ?array $picks = null, ?int $categoryId = null): void
    {
        DB::transaction(function () use ($id, $fields, $picks, $categoryId): void {
            $row = $this->find($id);

            if (isset($fields['kind']) && self::kindOf($fields['kind']) !== ActivityKind::from((string) $row->kind) && $row->peer_activity_id !== null) {
                throw new KeepException('A transfer between your own accounts stays a transfer. Remove it and add the activity again instead.');
            }

            $values = $this->values($fields + ['security_id' => $row->security_id, 'other_security_id' => $row->other_security_id], array_keys($fields));
            $values['updated_at'] = Clock::utc();
            DB::table('investment_activities')->where('id', $id)->update($values);

            if ($picks !== null) {
                DB::table('lot_picks')->where('sale_activity_id', $id)->delete();
                $this->setPicks($id, $picks === [] ? null : $picks);
            }

            $this->lots->rebuild();
            $this->cash->sync($id, $categoryId);

            if ($row->peer_activity_id !== null) {
                $this->cash->sync((int) $row->peer_activity_id);
            }
        });
    }

    /**
     * Remove an activity, with its cash and its chosen lots; a transfer's
     * other half goes with it. Refused, with nothing removed, when what is
     * left no longer adds up (a later sale would sell more than is held, or
     * names a lot this activity made).
     */
    public function remove(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = $this->find($id);
            $ids = array_values(array_filter([$id, $row->peer_activity_id === null ? null : (int) $row->peer_activity_id]));
            $batch = History::batch();

            foreach ($ids as $each) {
                $this->cash->forget($each, $batch);
            }

            // A chosen lot that names a lot made by what goes would leave its sale short:
            // the rebuild below refuses that, so the picks are not dropped silently.
            DB::table('investment_activities')->whereIn('id', $ids)->update(['peer_activity_id' => null]);
            $named = DB::table('lot_picks')->whereIn('origin_activity_id', $ids)->whereNotIn('sale_activity_id', $ids)->first();

            if ($named !== null) {
                $sale = $this->find((int) $named->sale_activity_id);
                throw new KeepException(sprintf('The sale of %s names a lot this activity made among its chosen lots. Change that sale\'s chosen lots first.', substr((string) $sale->date, 0, 10)));
            }

            DB::table('investment_activities')->whereIn('id', $ids)->delete();
            $this->lots->rebuild();
        });
    }

    // ---------------------------------------------------------------------

    /** @param  array<string, mixed>  $fields */
    private function insert(array $fields): int
    {
        foreach (['account_id', 'kind', 'date'] as $needed) {
            if (! isset($fields[$needed]) || $fields[$needed] === '') {
                throw new KeepException('An investment activity needs its account, its kind and its date.');
            }
        }

        $now = Clock::utc();

        return (int) DB::table('investment_activities')->insertGetId($this->values($fields, array_keys($fields)) + ['created_at' => $now, 'updated_at' => $now]);
    }

    /**
     * The row's values for the fields given, checked: a known kind, a
     * quantity at its security's scale, a price of up to 12 places.
     *
     * @param  array<string, mixed>  $fields  with the securities the quantities are of
     * @param  list<string>  $given  the fields to write
     * @return array<string, mixed>
     */
    private function values(array $fields, array $given): array
    {
        $unknown = array_diff($given, self::FIELDS);

        if ($unknown !== []) {
            throw new KeepException('An investment activity has no '.implode(', ', $unknown).'.');
        }

        $values = [];

        foreach ($given as $field) {
            $value = $fields[$field];

            $values[$field] = match ($field) {
                'kind' => self::kindOf($value)->value,
                'date', 'acquired_on' => $value === null ? null : substr((string) $value, 0, 10),
                'quantity', 'fee_quantity' => $this->quantity($value, $fields['security_id'] ?? null),
                'other_quantity' => $this->quantity($value, $fields['other_security_id'] ?? null),
                'price' => $value === null ? null : Price::of((string) $value)->toPlainString(),
                'basis_unknown' => (bool) $value,
                default => $value,
            };
        }

        return $values;
    }

    /** A quantity as plain text at its security's scale. */
    private function quantity(mixed $value, mixed $securityId): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $scale = $securityId === null ? null : DB::table('securities')->where('id', (int) $securityId)->value('scale');

        if ($scale === null) {
            throw new KeepException('A quantity needs its security or coin.');
        }

        return Quantity::of((string) $value, (int) $scale)->toPlainString();
    }

    /** @param  list<array{origin: int, quantity: string}>|null  $picks */
    private function setPicks(int $saleId, ?array $picks): void
    {
        if ($picks === null) {
            return;
        }

        $now = Clock::utc();

        foreach ($picks as $pick) {
            DB::table('lot_picks')->insert([
                'sale_activity_id' => $saleId,
                'origin_activity_id' => (int) $pick['origin'],
                'quantity' => (string) $pick['quantity'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function find(int $id): object
    {
        $row = DB::table('investment_activities')->where('id', $id)->first();

        if ($row === null) {
            throw new KeepException('That investment activity is not there any more.');
        }

        return $row;
    }

    private static function kindOf(mixed $kind): ActivityKind
    {
        $found = $kind instanceof ActivityKind ? $kind : ActivityKind::tryFrom((string) $kind);

        if ($found === null) {
            throw new KeepException('"'.$kind.'" is not a kind of investment activity Keep knows.');
        }

        return $found;
    }
}

<?php

namespace App\Invest;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Security;
use App\Money\Money;
use App\Money\Price;
use App\Money\Quantity;
use App\Support\KeepException;
use App\Support\Show;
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
 * 3. its cash rows are made, changed or deleted to match (CashLegs::sync());
 * 4. the activity's own history entry is written (added, changed with what
 *    changed from what, removed; its chosen lots), in the same batch as its
 *    cash rows' entries (plan step 8).
 *
 * Fields are the columns of investment_activities, as given: quantities as
 * plain decimal text, stored at the security's scale (a quantity with more
 * places than its security has is refused), money in whole cents, always a
 * plus amount. The screens (App\Http\Controllers\InvestmentActivityController)
 * and 0.5's importers write through here.
 *
 * Also (plan step 8):
 * - activity goes in an investment account only (brokerage, retirement,
 *   crypto exchange or crypto wallet); a transfer's two accounts both;
 * - a symbol change renames its security on its date: the security takes the
 *   symbol (and name) of its latest symbol change, each symbol change keeps
 *   the symbol and name it replaced, and removing one puts them back. Cash
 *   rows already written keep the payee they were written with; a row written
 *   or rewritten later says the symbol in force on its own date;
 * - after each change the lot methods' "fixed" stamp follows the sales
 *   (HoldingMethods::stampFixed()).
 *
 * The two halves of a transfer between your own accounts are added together
 * (addTransfer()), each naming the other, and are removed together.
 *
 * A file's rows are added together (addMany(), plan step 10): written, then
 * the lots worked out once, so a file of years of activity isn't replayed row
 * by row; a refusal names the row.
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
        private readonly HoldingMethods $methods,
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
            $batch = History::batch();
            $symbolChange = self::kindOf($fields['kind'] ?? null) === ActivityKind::SymbolChange;
            $base = $symbolChange ? $this->symbolBase((int) ($fields['security_id'] ?? 0)) : null;

            if ($symbolChange) {
                $fields = $this->symbolChangeFields($fields, null);
            }

            $id = $this->insert($fields);
            $this->setPicks($id, $picks);

            if ($symbolChange) {
                $this->renameFrom((int) $fields['security_id'], $base, $batch);
            }

            $this->lots->rebuild();
            $this->cash->sync($id, $categoryId, $batch);
            $this->methods->stampFixed();
            $this->recordAdded($id, $batch);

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
        if (($out['account_id'] ?? null) !== null && (int) ($out['account_id']) === (int) ($in['account_id'] ?? 0)) {
            throw new KeepException('A transfer goes between two different accounts.');
        }

        return DB::transaction(function () use ($out, $in): array {
            $batch = History::batch();
            $outId = $this->insert(['kind' => ActivityKind::TransferOut->value] + $out + ['other_account_id' => $in['account_id'] ?? null]);
            $inId = $this->insert(['kind' => ActivityKind::TransferIn->value] + $in + ['other_account_id' => $out['account_id'] ?? null]);
            DB::table('investment_activities')->where('id', $outId)->update(['peer_activity_id' => $inId]);
            DB::table('investment_activities')->where('id', $inId)->update(['peer_activity_id' => $outId]);
            $this->lots->rebuild();
            $this->methods->stampFixed();
            $this->recordAdded($outId, $batch);
            $this->recordAdded($inId, $batch);

            return [$outId, $inId];
        });
    }

    /**
     * Add many activities at once, in one database transaction (the activity
     * importer, plan step 10): every row written first, the lots worked out
     * once, then each one's cash, the lot methods' stamps and the history
     * entries, all in one history batch. When anything is refused (a field
     * the service refuses, the replay, an activity's cash) nothing is kept,
     * and the refusal names the entry's key (ActivityBatchRefused).
     *
     * Each entry is one of:
     * - ['fields' => [...], 'category' => ?int]: an activity as add() takes
     *   it, a stand-alone fee with its category (no transfer, no symbol
     *   change: those are added one at a time);
     * - ['transfer' => ['out' => [...], 'in' => [...]]]: a transfer's two
     *   halves, as addTransfer() takes them.
     *
     * Entries are written in the order given, which is the replay's last
     * tie-break on one day; a caller that wants a file's rows in date order
     * sorts them first.
     *
     * $importId, for an activity file (the follow-up to step 10), is the
     * import every entry belongs to: each activity, a transfer's two halves
     * both, is marked with it (investment_activities.import_id), and their
     * history entries name it, so the file can be undone as a whole
     * (removeMany()).
     *
     * @param  array<int|string, array{fields?: array<string, mixed>, category?: int|null, transfer?: array{out: array<string, mixed>, in: array<string, mixed>}}>  $entries  by the caller's keys
     * @return array<int|string, list<int>> the activity ids made for each key (a transfer's out half first)
     */
    public function addMany(array $entries, ?int $importId = null): array
    {
        return DB::transaction(function () use ($entries, $importId): array {
            $batch = History::batch();
            $made = [];
            $keyOf = [];

            foreach ($entries as $key => $entry) {
                try {
                    if (isset($entry['transfer'])) {
                        [$out, $in] = [$entry['transfer']['out'], $entry['transfer']['in']];

                        if (($out['account_id'] ?? null) !== null && (int) $out['account_id'] === (int) ($in['account_id'] ?? 0)) {
                            throw new KeepException('A transfer goes between two different accounts.');
                        }

                        $marked = $importId === null ? [] : ['import_id' => $importId];
                        $outId = $this->insert(['kind' => ActivityKind::TransferOut->value] + $marked + $out + ['other_account_id' => $in['account_id'] ?? null]);
                        $inId = $this->insert(['kind' => ActivityKind::TransferIn->value] + $marked + $in + ['other_account_id' => $out['account_id'] ?? null]);
                        DB::table('investment_activities')->where('id', $outId)->update(['peer_activity_id' => $inId]);
                        DB::table('investment_activities')->where('id', $inId)->update(['peer_activity_id' => $outId]);
                        $made[$key] = [$outId, $inId];
                    } else {
                        $kind = self::kindOf($entry['fields']['kind'] ?? null);

                        if (in_array($kind, [ActivityKind::TransferOut, ActivityKind::TransferIn, ActivityKind::SymbolChange], true)) {
                            throw new KeepException($kind === ActivityKind::SymbolChange ? 'A symbol change is added on its own.' : 'A transfer between your own accounts is added with both its halves together.');
                        }

                        $made[$key] = [$this->insert(($importId === null ? [] : ['import_id' => $importId]) + $entry['fields'])];
                    }
                } catch (ActivityBatchRefused $e) {
                    throw $e;
                } catch (KeepException $e) {
                    throw new ActivityBatchRefused($key, $e->getMessage());
                }

                foreach ($made[$key] as $id) {
                    $keyOf[$id] = $key;
                }
            }

            try {
                $this->lots->rebuild();
            } catch (ActivityRefused $e) {
                throw new ActivityBatchRefused($e->activityId === null ? null : ($keyOf[(int) $e->activityId] ?? null), $e->getMessage());
            } catch (KeepException $e) {
                throw new ActivityBatchRefused(null, $e->getMessage());
            }

            foreach ($entries as $key => $entry) {
                if (isset($entry['transfer'])) {
                    continue;
                }

                try {
                    $this->cash->sync($made[$key][0], $entry['category'] ?? null, $batch);
                } catch (KeepException $e) {
                    throw new ActivityBatchRefused($key, $e->getMessage());
                }
            }

            $this->methods->stampFixed();

            foreach ($made as $ids) {
                foreach ($ids as $id) {
                    $this->recordAdded($id, $batch, $importId);
                }
            }

            return $made;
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
            $batch = History::batch();
            $before = $this->described($id);
            $picksBefore = $before['picks'] ?? [];

            if (isset($fields['kind']) && self::kindOf($fields['kind']) !== ActivityKind::from((string) $row->kind) && $row->peer_activity_id !== null) {
                throw new KeepException('A transfer between your own accounts stays a transfer. Remove it and add the activity again instead.');
            }

            $kindAfter = isset($fields['kind']) ? self::kindOf($fields['kind']) : ActivityKind::from((string) $row->kind);
            $wasSymbolChange = ActivityKind::from((string) $row->kind) === ActivityKind::SymbolChange;

            if (($wasSymbolChange || $kindAfter === ActivityKind::SymbolChange) && array_key_exists('security_id', $fields) && (int) $fields['security_id'] !== (int) $row->security_id) {
                throw new KeepException('A symbol change stays with its security. Remove it and add it again for the other security instead.');
            }

            $base = $wasSymbolChange || $kindAfter === ActivityKind::SymbolChange ? $this->symbolBase((int) $row->security_id) : null;

            if ($kindAfter === ActivityKind::SymbolChange) {
                $fields = $this->symbolChangeFields($fields + ['security_id' => $row->security_id, 'date' => $row->date, 'new_symbol' => $row->new_symbol, 'new_name' => $row->new_name], $id);
            } elseif ($wasSymbolChange) {
                $fields += ['old_symbol' => null, 'new_symbol' => null, 'old_name' => null, 'new_name' => null];
            }

            if (array_key_exists('account_id', $fields)) {
                self::investmentAccount((int) $fields['account_id']);
            }

            $values = $this->values($fields + ['security_id' => $row->security_id, 'other_security_id' => $row->other_security_id], array_keys($fields));
            $values['updated_at'] = Clock::utc();
            DB::table('investment_activities')->where('id', $id)->update($values);

            if ($picks !== null) {
                DB::table('lot_picks')->where('sale_activity_id', $id)->delete();
                $this->setPicks($id, $picks === [] ? null : $picks);
            }

            if ($base !== null) {
                $this->renameFrom((int) $row->security_id, $base, $batch);
            }

            $this->lots->rebuild();
            $this->cash->sync($id, $categoryId, $batch);

            if ($row->peer_activity_id !== null) {
                $this->cash->sync((int) $row->peer_activity_id, null, $batch);
            }

            $this->methods->stampFixed();
            $after = $this->described($id);
            $picksAfter = $after['picks'] ?? [];
            unset($before['picks'], $after['picks']);
            $changed = array_keys(array_filter($after + array_fill_keys(array_keys($before), null), static fn ($value, $key): bool => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                History::record(Action::ACTIVITY_EDITED, 'investment_activity', $id, array_intersect_key($before, array_flip($changed)) + array_fill_keys(array_diff($changed, array_keys($before)), null), array_intersect_key($after, array_flip($changed)) + array_fill_keys(array_diff($changed, array_keys($after)), null), [
                    'account_id' => (int) DB::table('investment_activities')->where('id', $id)->value('account_id'),
                    'batch' => $batch,
                ]);
            }

            if ($picksBefore !== $picksAfter) {
                History::record(Action::LOTS_CHOSEN, 'investment_activity', $id, ['picks' => $picksBefore], ['picks' => $picksAfter], [
                    'account_id' => (int) DB::table('investment_activities')->where('id', $id)->value('account_id'),
                    'batch' => $batch,
                ]);
            }
        });
    }

    /**
     * Change both halves of a transfer between your own accounts together
     * (either half's id), so the lots are worked out once, with the two halves
     * agreeing. Only the fields given change on each half.
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $in
     */
    public function changeTransfer(int $id, array $out, array $in): void
    {
        DB::transaction(function () use ($id, $out, $in): void {
            $row = $this->find($id);

            if ($row->peer_activity_id === null) {
                throw new KeepException('That activity is not a transfer between your own accounts.');
            }

            [$outId, $inId] = ActivityKind::from((string) $row->kind) === ActivityKind::TransferOut ? [$id, (int) $row->peer_activity_id] : [(int) $row->peer_activity_id, $id];
            $batch = History::batch();
            $before = [];

            if (isset($out['account_id'], $in['account_id']) && (int) $out['account_id'] === (int) $in['account_id']) {
                throw new KeepException('A transfer goes between two different accounts.');
            }

            foreach ([[$outId, $out, $in['account_id'] ?? null], [$inId, $in, $out['account_id'] ?? null]] as [$half, $fields, $other]) {
                unset($fields['kind']);

                if ($other !== null) {
                    $fields['other_account_id'] = $other;
                }

                if (array_key_exists('account_id', $fields)) {
                    self::investmentAccount((int) $fields['account_id']);
                }

                $before[$half] = $this->described($half);
                $current = $this->find($half);
                $values = $this->values($fields + ['security_id' => $current->security_id, 'other_security_id' => $current->other_security_id], array_keys($fields));
                $values['updated_at'] = Clock::utc();
                DB::table('investment_activities')->where('id', $half)->update($values);
            }

            $this->lots->rebuild();
            $this->methods->stampFixed();

            foreach ([$outId, $inId] as $half) {
                $after = $this->described($half);
                $changed = array_keys(array_filter($after + array_fill_keys(array_keys($before[$half]), null), static fn ($value, $key): bool => ($before[$half][$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

                if ($changed !== []) {
                    History::record(Action::ACTIVITY_EDITED, 'investment_activity', $half, array_intersect_key($before[$half], array_flip($changed)) + array_fill_keys(array_diff($changed, array_keys($before[$half])), null), array_intersect_key($after, array_flip($changed)) + array_fill_keys(array_diff($changed, array_keys($after)), null), [
                        'account_id' => $after['account_id'],
                        'batch' => $batch,
                    ]);
                }
            }
        });
    }

    /**
     * Remove an activity, with its cash and its chosen lots; a transfer's
     * other half goes with it. Refused, with nothing removed, when what is
     * left no longer adds up (a later sale would sell more than is held, or
     * names a lot this activity made). A symbol change removed gives its
     * security back the symbol and name it replaced.
     */
    public function remove(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = $this->find($id);
            $ids = array_values(array_filter([$id, $row->peer_activity_id === null ? null : (int) $row->peer_activity_id]));
            $batch = History::batch();
            $symbolChange = ActivityKind::from((string) $row->kind) === ActivityKind::SymbolChange;
            $base = $symbolChange ? $this->symbolBase((int) $row->security_id) : null;
            $described = [];

            foreach ($ids as $each) {
                $described[$each] = $this->described($each);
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

            $accounts = DB::table('investment_activities')->whereIn('id', $ids)->pluck('account_id', 'id')->all();
            DB::table('investment_activities')->whereIn('id', $ids)->delete();

            if ($base !== null) {
                $this->renameFrom((int) $row->security_id, $base, $batch);
            }

            $this->lots->rebuild();
            $this->methods->stampFixed();

            foreach ($ids as $each) {
                History::record(Action::ACTIVITY_REMOVED, 'investment_activity', $each, $described[$each], null, [
                    'account_id' => (int) $accounts[$each],
                    'batch' => $batch,
                ]);
            }
        });
    }

    /**
     * Remove many activities at once, in one database transaction with one
     * rebuild of the lots and one history batch: an activity file undone as a
     * whole (the follow-up to plan step 10, App\Invest\ActivityFiles\
     * ActivityImports). Each one's cash goes with it, and a transfer's other
     * half (a file adds both halves, so both are normally in $ids already).
     *
     * Refused, with nothing removed, when:
     * - one is a symbol change (those are removed on their own, as they rename
     *   their security; a file never adds one);
     * - a sale that stays names a lot one of them made among its chosen lots;
     * - the replay refuses what is left (a later sale would sell more than is
     *   held): App\Invest\ActivityRefused, naming the activity refused.
     *
     * $batch and $importId let the caller's own history entry share the batch.
     *
     * @param  list<int>  $ids
     * @return list<int> the ids removed (with any transfer halves added)
     */
    public function removeMany(array $ids, ?string $batch = null, ?int $importId = null): array
    {
        return DB::transaction(function () use ($ids, $batch, $importId): array {
            $batch ??= History::batch();
            $rows = DB::table('investment_activities')->whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');

            foreach ($rows as $row) {
                if ($row->peer_activity_id !== null && ! $rows->has((int) $row->peer_activity_id)) {
                    $peer = DB::table('investment_activities')->where('id', $row->peer_activity_id)->first();

                    if ($peer !== null) {
                        $rows->put((int) $peer->id, $peer);
                    }
                }
            }

            $all = $rows->keys()->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all();

            if ($all === []) {
                return [];
            }

            foreach ($rows as $row) {
                if (ActivityKind::from((string) $row->kind) === ActivityKind::SymbolChange) {
                    throw new KeepException(sprintf('The symbol change of %s is removed on its own, from its own page.', Show::shortDay(substr((string) $row->date, 0, 10))));
                }
            }

            $named = DB::table('lot_picks')->whereIn('origin_activity_id', $all)->whereNotIn('sale_activity_id', $all)->orderBy('id')->first();

            if ($named !== null) {
                $sale = $this->find((int) $named->sale_activity_id);

                throw new ActivityRefused(sprintf(
                    'Sell on %s: its chosen lots name a lot made by an activity being removed. Choose its lots again first.',
                    Show::shortDay(substr((string) $sale->date, 0, 10)),
                ), (int) $sale->id);
            }

            $described = [];

            foreach ($all as $each) {
                $described[$each] = $this->described($each);
                $this->cash->forget($each, $batch);
            }

            DB::table('investment_activities')->whereIn('id', $all)->update(['peer_activity_id' => null]);
            DB::table('investment_activities')->whereIn('id', $all)->delete();
            $this->lots->rebuild();
            $this->methods->stampFixed();

            foreach ($all as $each) {
                History::record(Action::ACTIVITY_REMOVED, 'investment_activity', $each, $described[$each], null, [
                    'account_id' => (int) $described[$each]['account_id'],
                    'batch' => $batch,
                    'import_id' => $importId,
                ]);
            }

            return $all;
        });
    }

    /**
     * Write every stored quantity of a security again at a higher scale (its
     * decimal places raised, App\Invest\Securities), and work the lots out
     * again. The numbers don't change; only their written places do. The
     * security's own row is the caller's to change.
     */
    public function rescale(int $securityId, int $scale): void
    {
        DB::transaction(function () use ($securityId, $scale): void {
            $at = static fn (?string $q): ?string => $q === null ? null : Quantity::of($q, $scale)->toPlainString();

            foreach (DB::table('investment_activities')->where('security_id', $securityId)->get(['id', 'quantity', 'fee_quantity']) as $row) {
                DB::table('investment_activities')->where('id', $row->id)->update(['quantity' => $at($row->quantity), 'fee_quantity' => $at($row->fee_quantity)]);
            }

            foreach (DB::table('investment_activities')->where('other_security_id', $securityId)->get(['id', 'other_quantity']) as $row) {
                DB::table('investment_activities')->where('id', $row->id)->update(['other_quantity' => $at($row->other_quantity)]);
            }

            $sales = DB::table('investment_activities')->where('security_id', $securityId)->pluck('id')->all();

            foreach (DB::table('lot_picks')->whereIn('sale_activity_id', $sales)->get(['id', 'quantity']) as $pick) {
                DB::table('lot_picks')->where('id', $pick->id)->update(['quantity' => $at($pick->quantity)]);
            }

            DB::table('securities')->where('id', $securityId)->update(['scale' => $scale]);
            $this->lots->rebuild();
        });
    }

    /**
     * What the history keeps of an activity: its kind, account, date and the
     * fields its kind uses, with the security's symbol on its date, money as
     * plain amounts and its chosen lots.
     *
     * @return array<string, mixed>
     */
    public function described(int $id): array
    {
        $row = $this->find($id);
        $date = substr((string) $row->date, 0, 10);
        $symbol = static fn (mixed $security): ?string => $security === null ? null : Securities::symbolOn((int) $security, $date);
        $money = static fn (mixed $minor): ?string => $minor === null ? null : Money::ofMinor((int) $minor)->toPlainString();

        $values = [
            'kind' => (string) $row->kind,
            'account_id' => (int) $row->account_id,
            'date' => $date,
            'security' => $symbol($row->security_id),
            'quantity' => $row->quantity,
            'price' => $row->price,
            'amount' => $money($row->amount_minor),
            'fee' => $money($row->fee_minor),
            'basis' => $money($row->basis_minor),
            'basis_unknown' => (bool) $row->basis_unknown ? true : null,
            'acquired_on' => $row->acquired_on === null ? null : substr((string) $row->acquired_on, 0, 10),
            'ratio' => $row->ratio_new === null ? null : $row->ratio_new.':'.$row->ratio_old,
            'other_account_id' => $row->other_account_id === null ? null : (int) $row->other_account_id,
            'other_security' => $symbol($row->other_security_id),
            'other_quantity' => $row->other_quantity,
            'fee_quantity' => $row->fee_quantity,
            'new_symbol' => $row->new_symbol,
            'new_name' => $row->new_name,
            'memo' => $row->memo,
        ];

        $picks = DB::table('lot_picks')->where('sale_activity_id', $id)->orderBy('id')->get(['origin_activity_id', 'quantity'])
            ->map(static fn (object $p): array => ['origin' => (int) $p->origin_activity_id, 'quantity' => (string) $p->quantity])->all();

        return array_filter($values, static fn (mixed $v): bool => $v !== null) + ($picks === [] ? [] : ['picks' => $picks]);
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

        self::investmentAccount((int) $fields['account_id']);

        $now = Clock::utc();

        return (int) DB::table('investment_activities')->insertGetId($this->values($fields, array_keys($fields)) + ['created_at' => $now, 'updated_at' => $now]);
    }

    private function recordAdded(int $id, string $batch, ?int $importId = null): void
    {
        $described = $this->described($id);

        History::record(Action::ACTIVITY_ADDED, 'investment_activity', $id, null, $described, [
            'account_id' => $described['account_id'],
            'batch' => $batch,
            'import_id' => $importId,
        ]);
    }

    /** Refuse an account that is not one of the investment kinds. */
    private static function investmentAccount(int $accountId): void
    {
        $account = Account::query()->find($accountId);

        if ($account === null) {
            throw new KeepException('That account is not there any more.');
        }

        if (! $account->kind->isInvestment()) {
            throw new KeepException(sprintf(
                '%s is of the %s kind. Investment activity goes in a brokerage, retirement, crypto exchange or crypto wallet account: change its kind on its edit page, or choose another account.',
                $account->name,
                $account->kind->label(),
            ));
        }
    }

    /**
     * A symbol change's fields checked: its new symbol in capitals and not
     * another security's, its new name or none, and the symbol and name it
     * replaces (those in force the day before its date, worked out again for
     * every symbol change after it by renameFrom()).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function symbolChangeFields(array $fields, ?int $exceptId): array
    {
        $securityId = (int) ($fields['security_id'] ?? 0);

        if (Security::query()->find($securityId) === null) {
            throw new KeepException('A symbol change needs the security whose symbol changed.');
        }

        $new = Securities::symbol((string) ($fields['new_symbol'] ?? ''));
        Securities::refuseTaken($new, $securityId);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($fields['new_name'] ?? '')));

        if (mb_strlen($name) > Securities::NAME_MAX) {
            throw new KeepException('Keep the new name to '.Securities::NAME_MAX.' characters.');
        }

        $date = substr((string) ($fields['date'] ?? ''), 0, 10);
        $was = $this->namesBefore($securityId, $date, $exceptId);

        if ($new === $was['symbol'] && ($name === '' || $name === $was['name'])) {
            throw new KeepException(sprintf('%s is already its symbol on that day. Enter the new symbol, or a new name.', $new));
        }

        return array_replace($fields, [
            'new_symbol' => $new,
            'new_name' => $name === '' ? null : $name,
            'old_symbol' => $was['symbol'],
            'old_name' => $was['name'],
        ]);
    }

    /**
     * The symbol and name a security had before a day's symbol change: from
     * the symbol changes before it (leaving out the one being changed).
     *
     * @return array{symbol: string, name: string}
     */
    private function namesBefore(int $securityId, string $date, ?int $exceptId): array
    {
        $changes = array_values(array_filter(Securities::symbolChanges($securityId), static fn (object $c): bool => (int) $c->id !== $exceptId));
        $current = $this->symbolBase($securityId);
        $symbol = $current['symbol'];
        $name = $current['name'];

        foreach ($changes as $change) {
            if (substr((string) $change->date, 0, 10) >= $date) {
                break;
            }

            $symbol = (string) $change->new_symbol;
            $name = $change->new_name === null || $change->new_name === '' ? $name : (string) $change->new_name;
        }

        return ['symbol' => $symbol, 'name' => $name];
    }

    /**
     * The symbol and name a security had before any of its symbol changes:
     * what its first one replaced, or what it has now when it has none.
     *
     * @return array{symbol: string, name: string}
     */
    private function symbolBase(int $securityId): array
    {
        $changes = Securities::symbolChanges($securityId);

        if ($changes !== []) {
            return ['symbol' => (string) $changes[0]->old_symbol, 'name' => (string) $changes[0]->old_name];
        }

        $security = Security::query()->find($securityId);

        return ['symbol' => (string) $security?->symbol, 'name' => (string) $security?->name];
    }

    /**
     * Work a security's symbol changes out again from its first symbol and
     * name: each one replaces the symbol and name in force before it, and the
     * security takes those of the last one (or its first ones, when none is
     * left). Its new symbol must not be another security's.
     *
     * @param  array{symbol: string, name: string}  $base
     */
    private function renameFrom(int $securityId, array $base, string $batch): void
    {
        $symbol = $base['symbol'];
        $name = $base['name'];

        foreach (Securities::symbolChanges($securityId) as $change) {
            if ((string) $change->old_symbol !== $symbol || (string) $change->old_name !== $name) {
                DB::table('investment_activities')->where('id', $change->id)->update(['old_symbol' => $symbol, 'old_name' => $name]);
            }

            $symbol = (string) $change->new_symbol;
            $name = $change->new_name === null || $change->new_name === '' ? $name : (string) $change->new_name;
        }

        $security = Security::query()->findOrFail($securityId);

        if ($security->symbol === $symbol && $security->name === $name) {
            return;
        }

        Securities::refuseTaken($symbol, $securityId);
        $before = ['symbol' => $security->symbol, 'name' => $security->name];
        $security->symbol = $symbol;
        $security->name = $name;
        $security->save();
        History::record(Action::SECURITY_RENAMED, 'security', $securityId, $before, ['symbol' => $symbol, 'name' => $name], ['batch' => $batch]);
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
                'price' => $value === null || $value === '' ? null : Price::of((string) $value)->toPlainString(),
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

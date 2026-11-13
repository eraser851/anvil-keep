<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Support\DateOnly;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sorts a statement's rows for one account into what happens to each
 * (mockup questions KM9, KM10 and KM15). Nothing is ever dropped silently:
 * every row ends up in one list, with its reason.
 *
 * In this order:
 * 1. A row that could not be read stays out, with the reason.
 * 2. A row dated on or before the account's opening date stays out: the
 *    opening balance is the balance at the end of that day, so it holds it.
 * 3. An OFX row whose bank id (FITID) is already on a transaction in the
 *    account, with the same date and amount, is that same transaction:
 *    skipped and counted (KM10), with "Import anyway" (Keep 0.3, plan
 *    decision W2). The same id with another date or amount is a new row:
 *    "The bank reused this id". Bank ids are compared whatever their letter
 *    case, on every engine alike.
 * 4. A possible duplicate, offered with "Skip it" chosen (KM9):
 *    - an OFX row whose bank id is on a transaction you deleted (KM15);
 *    - an OFX row repeating an earlier row of the same file;
 *    - a row with the same date, amount and bank's description as a
 *      transaction already in the account, compared with the bank's original
 *      text, so a renamed payee never hides one (KM10). An OFX row with a
 *      bank id is compared only with transactions that have none (such as
 *      ones that came from a CSV file);
 *    - a row with the same date, amount and description as a transaction you
 *      deleted (KM15);
 *    - a row with the same amount, within the transfer window, as the other
 *      side of a transfer that Keep added in this account (it may be the
 *      bank's own record of that transfer).
 *    Each existing transaction or deletion is matched by one row at most, so
 *    two identical coffees on one day in a file are two possible duplicates
 *    only when Keep already has two.
 * 5. Anything else is new. When a transaction typed by hand in the account
 *    has the same amount within 5 days, the row offers it: "Looks like one
 *    you typed" (Keep 0.3, plan decision W4), not ticked. Ticked, the row is
 *    matched with it instead of added.
 */
final class DuplicateFinder
{
    /**
     * @param  list<StatementRow>  $rows
     * @param  list<int>  $keep  the rows of possible duplicates chosen to keep
     * @param  bool  $isNew  the account is being added from this file, so nothing is in it yet
     * @param  array<int, int>  $matches  by row, the transaction typed by hand ticked as the same
     * @return list<PreviewRow>
     */
    public function classify(Account $account, array $rows, array $keep = [], bool $isNew = false, array $matches = []): array
    {
        $dates = array_values(array_filter(array_map(static fn (StatementRow $r): ?string => $r->date, $rows)));
        $existing = new Collection;
        $deletions = new Collection;

        if (! $isNew && $dates !== []) {
            $days = (int) config('keep.transfer_match_days', 5);
            $from = DateOnly::parse(min($dates))->subDays($days)->format('Y-m-d');
            $to = DateOnly::parse(max($dates))->addDays($days)->format('Y-m-d');
            $existing = Transaction::query()->where('account_id', $account->id)->whereBetween('date', [$from, $to])->orderBy('id')->get();
            $deletions = RememberedDeletion::query()->where('account_id', $account->id)->orderBy('id')->get();
        }

        $wanted = array_values(array_unique(array_filter(array_map(static fn (StatementRow $r): ?string => $r->fitid === null ? null : self::idKey($r->fitid), $rows))));
        $fitids = new Collection;

        foreach (array_chunk($wanted, 500) as $chunk) {
            $fitids = $fitids->merge(Transaction::query()
                ->where('account_id', $account->id)
                ->whereIn(DB::raw('lower(fitid)'), $chunk)
                ->orderBy('id')
                ->get()
                ->all());
        }

        $fitids = $fitids->keyBy(fn (Transaction $t): string => self::idKey((string) $t->fitid));

        $claimed = [];
        $claimedDeletions = [];
        $opening = $account->opening_date->format('Y-m-d');
        $result = [];

        foreach ($rows as $row) {
            $result[] = $this->one($row, $account, $opening, $existing, $deletions, $fitids, $claimed, $claimedDeletions, in_array($row->line, $keep, true), $matches[$row->line] ?? null);
        }

        return $result;
    }

    /** A bank id as Keep compares it: whatever its letter case (MySQL and MariaDB compare so; SQLite now does too). */
    public static function idKey(string $fitid): string
    {
        return mb_strtolower($fitid);
    }

    /**
     * @param  Collection<int, Transaction>  $existing
     * @param  Collection<int, RememberedDeletion>  $deletions
     * @param  Collection<string, Transaction>  $fitids
     * @param  array<int, true>  $claimed
     * @param  array<int, true>  $claimedDeletions
     */
    private function one(StatementRow $row, Account $account, string $opening, Collection $existing, Collection $deletions, Collection $fitids, array &$claimed, array &$claimedDeletions, bool $keep, ?int $matchWith): PreviewRow
    {
        if (! $row->isReadable()) {
            return new PreviewRow($row, RowStatus::UNREADABLE, $row->problem);
        }

        if ($row->date <= $opening) {
            return new PreviewRow($row, RowStatus::BEFORE_OPENING, sprintf(
                "On or before %s's opening date (%s), so its opening balance already includes it.",
                $account->name,
                DateOnly::parse($opening)->format('M j, Y'),
            ));
        }

        $possible = $keep ? RowStatus::DUPLICATE_KEPT : RowStatus::DUPLICATE_SKIPPED;

        $reused = null;

        if ($row->fitid !== null && isset($fitids[self::idKey($row->fitid)])) {
            $same = $fitids[self::idKey($row->fitid)];

            // One you typed and matched with the bank's row (W4) keeps your date, within the 5 days it matched in.
            $sameDay = $same->date->format('Y-m-d') === $row->date
                || ($same->source === Transaction::TYPED && abs($same->date->diffInDays(DateOnly::parse($row->date))) <= (int) config('keep.transfer_match_days', 5));

            if ($sameDay && $same->amount_minor === $row->amount?->minor()) {
                $claimed[$same->id] = true;
                $reason = sprintf('Already in Keep: %s on %s has the same bank id, date and amount.', $same->payee, $same->date->format('M j, Y'));

                return $keep
                    ? new PreviewRow($row, RowStatus::DUPLICATE_KEPT, $reason.' You chose to import it anyway.', 'transaction', $same)
                    : new PreviewRow($row, RowStatus::ALREADY, $reason, 'transaction', $same);
            }

            // The same id on another date or amount: a bank that numbers its rows anew in each download (W2).
            $reused = sprintf('The bank reused this id: %s on %s, already in Keep, has it too, for %s. This is another transaction.', $same->payee, $same->date->format('M j, Y'), $same->amount()->formatSigned());
        }

        if ($row->fitid !== null && $reused === null) {
            $deleted = $deletions->first(fn (RememberedDeletion $d): bool => $d->fitid !== null && self::idKey($d->fitid) === self::idKey((string) $row->fitid) && ! isset($claimedDeletions[$d->id]));

            if ($deleted !== null) {
                $claimedDeletions[$deleted->id] = true;

                return new PreviewRow($row, $possible, sprintf('Deleted before: you deleted a transaction with the same bank id on %s.', $deleted->deleted_at->format('M j, Y')), 'deletion', null, $deleted);
            }
        }

        if ($row->repeatOf !== null) {
            return new PreviewRow($row, $possible, "The same bank id, date, amount and description as row {$row->repeatOf} of this file.", 'row', null, null, $row->repeatOf);
        }

        $text = StatementRow::comparable($row->bankText);
        $amount = $row->amount->minor();

        $match = $existing->first(fn (Transaction $t): bool => ! isset($claimed[$t->id])
            && $t->bank_text !== null
            && ($row->fitid === null || $t->fitid === null)
            && $t->date->format('Y-m-d') === $row->date
            && $t->amount_minor === $amount
            && StatementRow::comparable($t->bank_text) === $text);

        if ($match !== null) {
            $claimed[$match->id] = true;
            $import = $match->import;
            $from = $import === null ? '' : sprintf(', imported %s from %s', $import->imported_at->format('M j, Y'), $import->file_name);

            return new PreviewRow($row, $possible, sprintf('The same date, amount and description as %s, already in %s%s.', $match->payee, $account->name, $from), 'transaction', $match);
        }

        $deleted = $deletions->first(fn (RememberedDeletion $d): bool => ! isset($claimedDeletions[$d->id])
            && $d->date->format('Y-m-d') === $row->date
            && $d->amount_minor === $amount
            && StatementRow::comparable($d->bank_text) === $text);

        if ($deleted !== null) {
            $claimedDeletions[$deleted->id] = true;

            return new PreviewRow($row, $possible, sprintf('Deleted before: you deleted a transaction with the same date, amount and description on %s.', $deleted->deleted_at->format('M j, Y')), 'deletion', null, $deleted);
        }

        $days = (int) config('keep.transfer_match_days', 5);
        $side = $existing->first(fn (Transaction $t): bool => ! isset($claimed[$t->id])
            && $t->source === Transaction::OTHER_SIDE
            && $t->amount_minor === $amount
            && abs($t->date->diffInDays(DateOnly::parse($row->date))) <= $days);

        if ($side !== null) {
            $claimed[$side->id] = true;

            return new PreviewRow($row, $possible, sprintf('The same amount as the other side of a transfer that Keep added in %s on %s. This may be the bank\'s record of the same transfer.', $account->name, $side->date->format('M j, Y')), 'transaction', $side);
        }

        // A transaction typed by hand with the same amount within 5 days (W4): offered, not ticked.
        $typed = $existing->filter(fn (Transaction $t): bool => ! isset($claimed[$t->id])
            && $t->source === Transaction::TYPED
            && $t->fitid === null
            && $t->bank_text === null
            && $t->amount_minor === $amount
            && abs($t->date->diffInDays(DateOnly::parse($row->date))) <= $days)
            ->sortBy(fn (Transaction $t): array => [abs($t->date->diffInDays(DateOnly::parse($row->date))), $t->id])
            ->first();

        if ($typed !== null) {
            $claimed[$typed->id] = true;

            if ($matchWith === $typed->id) {
                return new PreviewRow($row, RowStatus::MATCHED, sprintf('Matched with %s on %s, which you typed: it keeps your payee, category and memo and takes the bank\'s text and id.', $typed->payee, $typed->date->format('M j, Y')), 'transaction', null, null, null, $typed);
            }
        }

        return new PreviewRow($row, RowStatus::ADDED, $reused, null, null, null, null, $typed);
    }
}

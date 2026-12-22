<?php

namespace App\Invest\ActivityFiles;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invest\ActivityKind;
use App\Invest\ActivityPreview;
use App\Invest\ActivityRefused;
use App\Invest\ActivityService;
use App\Invest\DisplayOrder;
use App\Invest\Securities;
use App\Models\Account;
use App\Models\Import;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An investment account's activity files, as imports (Keep 0.5, plan section
 * G, "undone as a whole"; the follow-up to step 10, decision (ee)): the list
 * of past ones, what undoing one would do, and the undo.
 *
 * Undoing a file removes every activity still marked with it
 * (investment_activities.import_id), both halves of each transfer it added,
 * with their cash, through App\Invest\ActivityService::removeMany(): one
 * database transaction, one rebuild of the lots, one history batch (each
 * activity's "removed" entry and the file's "undone" entry). It is refused,
 * with nothing removed, when what would be left doesn't add up (a later sale
 * needs a lot the file bought, or names one among its chosen lots); the
 * reason names that activity. It asks first, as removing one activity does
 * (plan step 8), when any of the file's cash rows is ticked on a finished
 * reconciliation; that statement is then marked "Changed since".
 *
 * Activities of the file changed after the import (their fields, or a sale's
 * lots chosen) go with it as well: they are still the file's, and an undo
 * puts the accounts back as they were before the file, as a statement's undo
 * removes transactions categorized since. The confirmation lists each of them
 * first. Activities typed by hand are never removed; one removed by hand since
 * the import is simply not there any more.
 */
final class ActivityImports
{
    public function __construct(private readonly ActivityService $service) {}

    /**
     * The activity files imported, newest first, of one account or all.
     *
     * @return Collection<int, Import>
     */
    public function list(?int $accountId = null): Collection
    {
        return Import::query()->activityFiles()
            ->when($accountId !== null, fn ($q) => $q->where(fn ($q) => $q->where('account_id', $accountId)
                // A transfer's other half went into another account: the file shows there too.
                ->orWhereIn('id', DB::table('investment_activities')->where('account_id', $accountId)->whereNotNull('import_id')->select('import_id'))))
            ->orderByDesc('imported_at')->orderByDesc('id')->get();
    }

    /**
     * The activities still marked with a file, in id order.
     *
     * @return list<int>
     */
    public static function activityIds(Import $import): array
    {
        return DB::table('investment_activities')->where('import_id', $import->id)->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * What undoing a file would do, for its confirm page:
     * - ids: the activities that would go (both halves of each transfer);
     * - accounts: the accounts they are in, by name;
     * - cash: how many cash rows go with them;
     * - changed: those changed since the import (their fields, or a sale's
     *   lots chosen), each "Sell QRTZ on Apr 30, 2026: its lots were chosen";
     * - removed_since: how many of the file's activities were removed one at
     *   a time since (not there to undo);
     * - reconciled: cash rows on a finished reconciliation, as
     *   ActivityPreview::reconciledOnRemove() lists them;
     * - refusal: why it can't be undone as things are, or null.
     *
     * @return array{ids: list<int>, accounts: list<string>, cash: int, changed: list<string>, removed_since: int, reconciled: list<array<string, string>>, refusal: string|null}
     */
    public function undoPreview(Import $import): array
    {
        $ids = self::activityIds($import);
        $imported = DB::table('activity_history')->where('action', Action::ACTIVITY_FILE_IMPORTED)->where('subject_type', 'import')->where('subject_id', $import->id)->value('new_values');
        $made = $imported === null ? count($ids) : (int) (json_decode((string) $imported, true)['activities'] ?? count($ids));
        $accounts = DisplayOrder::accounts(Account::query()->whereIn('id', DB::table('investment_activities')->whereIn('id', $ids)->distinct()->pluck('account_id'))->get())->pluck('name')->all();
        $own = DB::table('investment_activities')->whereIn('id', $ids)->whereNotNull('transaction_id')->pluck('transaction_id')->all();
        $cash = $ids === [] ? 0 : DB::table('transactions')->where(fn ($q) => $q->whereIn('investment_activity_id', $ids)->orWhereIn('id', $own))->count();
        $refusal = null;

        if ($ids !== []) {
            // The undo itself, made and rolled back: what it would refuse is said before the button.
            ActivityPreview::beginWriting();

            try {
                $this->service->removeMany($ids);
            } catch (ActivityRefused $e) {
                $refusal = $this->refusalWords($e->getMessage(), $e->activityId === null ? null : (int) $e->activityId);
            } catch (KeepException $e) {
                $refusal = $this->refusalWords($e->getMessage(), null);
            } finally {
                DB::rollBack();
            }
        }

        return [
            'ids' => $ids,
            'accounts' => $accounts,
            'cash' => $cash,
            'changed' => $this->changedSince($ids),
            'removed_since' => max(0, $made - count($ids)),
            'reconciled' => ActivityPreview::reconciledOnRemove($ids),
            'refusal' => $refusal,
        ];
    }

    /**
     * Undo a file as a whole. $reconciledOk is the person's "Undo it anyway"
     * when its cash is on a finished reconciliation; without it, that is
     * refused.
     *
     * @return int how many activities were removed
     *
     * @throws KeepException when it can't be undone; nothing is removed
     */
    public function undo(Import $import, bool $reconciledOk = false): int
    {
        return Saving::run(function () use ($import, $reconciledOk): int {
            $import->refresh();

            if (! $import->isActivityFile()) {
                throw new KeepException('That import is a statement. Undo it from Spending › Imports.');
            }

            if ($import->isUndone()) {
                throw new KeepException('This file was already undone on '.$import->undone_at->format('M j, Y').'.');
            }

            $ids = self::activityIds($import);

            if (! $reconciledOk && ActivityPreview::reconciledOnRemove($ids) !== []) {
                throw new KeepException('Some of this file\'s cash is on a finished reconciliation. Undo it from its page, which asks first.');
            }

            $changed = $this->changedSince($ids);
            $batch = History::batch();

            try {
                $removed = $this->service->removeMany($ids, $batch, $import->id);
            } catch (ActivityRefused $e) {
                throw new KeepException($this->refusalWords($e->getMessage(), $e->activityId === null ? null : (int) $e->activityId));
            } catch (KeepException $e) {
                throw new KeepException($this->refusalWords($e->getMessage(), null));
            }

            $import->undone_at = Clock::utc();
            $import->undone_by = auth()->id();
            $import->removed_count = count($removed);
            $import->save();

            History::record(Action::ACTIVITY_FILE_UNDONE, 'import', $import->id, ['activities' => $removed], [
                'file_name' => $import->file_name,
                'removed' => count($removed),
                'changed_since' => count($changed),
            ], ['import_id' => $import->id, 'account_id' => $import->account_id, 'batch' => $batch]);

            return count($removed);
        });
    }

    /**
     * The file's activities changed since the import, in words: an "edited"
     * or "lots chosen" entry in their history, which only a change after the
     * import writes.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function changedSince(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $changed = DB::table('activity_history')->where('subject_type', 'investment_activity')->whereIn('subject_id', $ids)
            ->whereIn('action', [Action::ACTIVITY_EDITED, Action::LOTS_CHOSEN])->orderBy('subject_id')->get(['subject_id', 'action'])
            ->groupBy('subject_id');
        $words = [];

        foreach ($changed as $id => $entries) {
            $actions = $entries->pluck('action')->unique()->all();
            $what = match (true) {
                in_array(Action::ACTIVITY_EDITED, $actions, true) && in_array(Action::LOTS_CHOSEN, $actions, true) => 'changed, and its lots chosen',
                in_array(Action::LOTS_CHOSEN, $actions, true) => 'its lots were chosen',
                default => 'changed',
            };
            $words[] = self::name((int) $id).': '.$what;
        }

        return $words;
    }

    /** "the sale of QRTZ on Jun 1, 2026 in Harborview Brokerage". */
    private static function name(int $id): string
    {
        $row = DB::table('investment_activities')->where('id', $id)->first();

        if ($row === null) {
            return 'an activity';
        }

        $date = substr((string) $row->date, 0, 10);
        $symbol = $row->security_id === null ? '' : ' of '.Securities::symbolOn((int) $row->security_id, $date);
        $account = (string) Account::query()->whereKey($row->account_id)->value('name');

        $kind = ActivityKind::from((string) $row->kind);
        $noun = match ($kind) {
            ActivityKind::Sell => 'sale',
            ActivityKind::Trade => 'trade',
            default => mb_strtolower($kind->label()),
        };

        return sprintf('the %s%s on %s in %s', $noun, $symbol, Show::shortDay($date), $account);
    }

    /**
     * The refusal in the page's words, naming the activity refused: "Without
     * this file, the sale of QRTZ on Jun 1, 2026 in Harborview Brokerage would
     * be refused: 15.000000 is more than the 5.000000 held on Jun 1, 2026.
     * Remove or change that activity first, then undo the file."
     */
    private function refusalWords(string $message, ?int $activityId): string
    {
        if ($activityId === null) {
            return sprintf('Without this file, Keep\'s other activity would no longer add up: %s Nothing was undone.', $message);
        }

        // The replay's message starts "Sell on Jun 1, 2026: "; the activity is named here instead.
        $reason = (string) preg_replace('/^[A-Z][a-z ]+ on [A-Z][a-z]{2} \d{1,2}, \d{4}: /', '', $message);

        return sprintf('Without this file, %s would be refused: %s Remove or change that activity first, then undo the file. Nothing was undone.', self::name($activityId), $reason);
    }
}

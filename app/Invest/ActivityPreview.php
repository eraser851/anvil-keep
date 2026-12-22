<?php

namespace App\Invest;

use App\Models\Account;
use App\Models\Security;
use App\Models\Transaction;
use App\Money\Money;
use App\Money\Quantity;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The activity form's preview, "What this makes" (Keep 0.5, plan step 8,
 * mockups YM10 to YM25): the change is made through ActivityService for real,
 * inside a database transaction that is then rolled back, so the preview is
 * exactly what saving would make (its cash, the lots it makes, a sale's pieces
 * and the lots left) and nothing is kept. A refusal is the service's own
 * words.
 *
 * It also says which of the activity's cash rows are on a finished
 * reconciliation and would change (amount, date or account) or go: the
 * screens ask before saving such a change (step 7's leftover).
 *
 * Everything returned is plain text, so the form can carry it to the next
 * page.
 */
final class ActivityPreview
{
    public function __construct(private readonly Lots $lots) {}

    /**
     * Make the change, read what it made, and undo it.
     *
     * @param  Closure(): (int|list<int>)  $write  the change through ActivityService, giving the activities' ids
     * @param  list<int>  $existing  the activities being changed or removed (their cash rows as they are now)
     * @return array{error: ?string, cash: list<array<string, mixed>>, made: list<array<string, mixed>>, pieces: list<array<string, mixed>>, left: list<array<string, mixed>>, split: list<string>, reconciled: list<array<string, string>>}
     */
    public function run(Closure $write, array $existing = []): array
    {
        $result = ['error' => null, 'cash' => [], 'made' => [], 'pieces' => [], 'left' => [], 'split' => [], 'reconciled' => []];

        self::beginWriting();

        try {
            $rowsBefore = self::cashRows($existing);
            $ids = (array) $write();
            $ids = array_values(array_unique(array_merge($ids, ...array_map(static fn (int $id): array => array_filter([(int) DB::table('investment_activities')->where('id', $id)->value('peer_activity_id')]), $ids))));
            $result['cash'] = array_map(self::cashLine(...), self::cashRows($ids)->all());
            $result['made'] = $this->made($ids);
            $result['pieces'] = $this->pieces($ids);
            $result['left'] = $this->left($ids);
            $result['split'] = $this->splitNotes($ids);
            $result['reconciled'] = self::reconciledTouched($rowsBefore, self::cashRows($ids));
        } catch (KeepException $e) {
            $result['error'] = $e->getMessage();
            $result['reconciled'] = [];
        } finally {
            DB::rollBack();
        }

        return $result;
    }

    /**
     * Make the change and keep it, unless it alters cash on a finished
     * reconciliation and nobody was asked. The preview looked at that before
     * this save's turn, and a statement may have been finished since; so it is
     * looked at again here, and nothing is kept when there is something to ask.
     *
     * @param  Closure(): (int|list<int>)  $write  as run() takes it
     * @param  list<int>  $existing  the activities being changed
     * @return list<array<string, string>> the reconciled cash to ask about; empty when it was saved
     */
    public function save(Closure $write, array $existing, bool $reconciledOk): array
    {
        try {
            Saving::run(static function () use ($write, $existing, $reconciledOk): void {
                $before = self::cashRows($existing);
                $write();
                $touched = $reconciledOk ? [] : self::reconciledTouched($before, self::cashRows($existing));

                if ($touched !== []) {
                    throw new CashIsReconciled($touched);
                }
            });
        } catch (CashIsReconciled $e) {
            return $e->rows;
        }

        return [];
    }

    /**
     * Start a transaction that will be rolled back, holding the write lock from its start.
     *
     * On SQLite a deferred transaction that reads first and writes later fails at once
     * ("database is locked") when another write is under way, as two previews opened at the
     * same moment would be; one that takes the lock first waits its turn (the busy timeout).
     * An update of no row takes it. On MySQL and MariaDB it takes its turn as every save does
     * (Saving), since it makes the change for real before undoing it.
     */
    public static function beginWriting(): void
    {
        Saving::begin();

        if (DB::connection()->getDriverName() === 'sqlite' && DB::transactionLevel() === 1) {
            DB::update('update investment_activities set id = id where 1 = 0');
        }
    }

    /**
     * Which of the activities' cash rows are on a finished reconciliation and
     * would change or go if they were removed (for the remove confirm).
     *
     * @param  list<int>  $ids
     * @return list<array<string, string>>
     */
    public static function reconciledOnRemove(array $ids): array
    {
        return self::reconciledTouched(self::cashRows($ids), collect());
    }

    /**
     * The open lots of a holding just before an activity (a stand-in for the
     * one being entered), for the sale form's "Held on" and its lot picker:
     * each lot's maker, the day acquired, what is open and its basis.
     *
     * @return array{held: string, lots: list<array<string, mixed>>}
     */
    public function lotsBefore(int $accountId, Security $security, string $date, ActivityKind $kind, ?int $replacing = null): array
    {
        $standIn = new Activity(id: 'new', accountId: $accountId, kind: $kind, date: $date, securityId: $security->id);

        try {
            $lots = $this->lots->before($standIn, $replacing)->openLots($accountId, $security->id);
        } catch (Throwable) {
            $lots = [];
        }

        $held = Quantity::sum(array_map(static fn (Lot $lot): Quantity => $lot->quantityOpen, $lots), $security->scale);

        return [
            'held' => $held->toPlainString(),
            'lots' => array_map(static fn (Lot $lot): array => [
                'origin' => (int) $lot->originActivityId,
                'acquired' => $lot->acquiredOn,
                'quantity' => $lot->quantityOpen->toPlainString(),
                'basis' => $lot->basisOpen?->format(),
                'term' => HoldingPeriod::term($lot->acquiredOn, $date) === Term::Long ? 'Long' : 'Short',
            ], $lots),
        ];
    }

    // ---------------------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Transaction>
     */
    private static function cashRows(array $ids)
    {
        if ($ids === []) {
            return collect();
        }

        $own = DB::table('investment_activities')->whereIn('id', $ids)->whereNotNull('transaction_id')->pluck('transaction_id')->all();

        return Transaction::query()->with(['account', 'category.group', 'reconciliation'])
            ->where(fn ($q) => $q->whereIn('investment_activity_id', $ids)->orWhereIn('id', $own))
            ->orderBy('id')->get()->keyBy('id');
    }

    /** @return array<string, mixed> */
    private static function cashLine(Transaction $row): array
    {
        return [
            'account' => $row->account->name,
            'date' => Show::shortDay($row->date),
            'payee' => $row->payee,
            'amount' => $row->amount()->formatSigned(),
            'out' => $row->amount()->isNegative(),
            'trade_leg' => $row->isTradeLeg(),
            'category' => $row->category?->label(),
        ];
    }

    /**
     * @param  Collection<int, Transaction>  $before
     * @param  Collection<int, Transaction>  $after
     * @return list<array<string, string>>
     */
    private static function reconciledTouched($before, $after): array
    {
        $touched = [];

        foreach ($before as $id => $row) {
            if (! $row->isReconciled() || $row->reconciliation === null || ! $row->reconciliation->isFinished()) {
                continue;
            }

            $now = $after->get($id);
            $changed = $now === null
                || $now->amount_minor !== $row->amount_minor
                || $now->date->format('Y-m-d') !== $row->date->format('Y-m-d')
                || $now->account_id !== $row->account_id;

            if ($changed) {
                $touched[] = [
                    'account' => $row->account->name,
                    'payee' => $row->payee,
                    'amount' => $row->amount()->formatSigned(),
                    'date' => Show::shortDay($row->date),
                    'statement' => Show::day($row->reconciled_on),
                    'what' => $now === null ? 'removed' : 'changed',
                ];
            }
        }

        return $touched;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function made(array $ids): array
    {
        return DB::table('lots')->whereIn('origin_activity_id', $ids)->orderBy('id')->get()->map(static function (object $lot): array {
            $security = Security::query()->find($lot->security_id);

            return [
                'account' => (string) Account::query()->whereKey($lot->account_id)->value('name'),
                'symbol' => (string) $security?->symbol,
                'acquired' => substr((string) $lot->acquired_on, 0, 10),
                'quantity' => (string) $lot->quantity_original,
                'basis' => $lot->basis_original_minor === null ? null : Money::ofMinor((int) $lot->basis_original_minor)->format(),
            ];
        })->all();
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function pieces(array $ids): array
    {
        return DB::table('sale_pieces')->whereIn('sale_activity_id', $ids)->orderBy('id')->get()->map(static function (object $piece): array {
            $gain = $piece->basis_minor === null ? null : Money::ofMinor((int) $piece->proceeds_minor - (int) $piece->basis_minor);

            return [
                'acquired' => substr((string) $piece->acquired_on, 0, 10),
                'quantity' => (string) $piece->quantity,
                'proceeds' => Money::ofMinor((int) $piece->proceeds_minor)->format(),
                'basis' => $piece->basis_minor === null ? null : Money::ofMinor((int) $piece->basis_minor)->format(),
                'gain' => $gain?->formatSigned(),
                'term' => $piece->term === 'long' ? 'Long' : 'Short',
            ];
        })->all();
    }

    /**
     * What a split drops below the security's decimal places, in the mockup's
     * words (act-split.html; plan section D, decision (iiii)): "Nothing falls
     * below 6 decimal places, so nothing is dropped.", or the fraction cut
     * from the lots, exactly.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function splitNotes(array $ids): array
    {
        $splits = DB::table('investment_activities')->whereIn('id', $ids)->where('kind', ActivityKind::Split->value)->orderBy('id')->get();

        if ($splits->isEmpty()) {
            return [];
        }

        $dropped = $splits->contains(static fn (object $s): bool => (int) $s->ratio_old > 1) ? $this->lots->droppedBySplit() : [];
        $notes = [];

        foreach ($splits as $split) {
            $security = Security::query()->find($split->security_id);
            $places = Show::count((int) $security?->scale, 'decimal place');

            $notes[] = isset($dropped[(int) $split->id])
                ? sprintf('A fraction of %s %s falls below %s and is dropped from the lots. Record any cash in lieu paid for it.', Quantity::fractionText($dropped[(int) $split->id]), (string) $security?->symbol, $places)
                : sprintf('Nothing falls below %s, so nothing is dropped.', $places);
        }

        return $notes;
    }

    /**
     * The open lots, after the change, of each holding the activities touch.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function left(array $ids): array
    {
        $holdings = [];

        foreach (DB::table('investment_activities')->whereIn('id', $ids)->get() as $row) {
            if ($row->security_id !== null && ! in_array($row->kind, [ActivityKind::Dividend->value, ActivityKind::Interest->value, ActivityKind::Fee->value], true)) {
                $holdings[$row->account_id.'|'.$row->security_id] = [(int) $row->account_id, (int) $row->security_id];
            }

            if ($row->other_security_id !== null) {
                $holdings[$row->account_id.'|'.$row->other_security_id] = [(int) $row->account_id, (int) $row->other_security_id];
            }
        }

        $left = [];

        foreach ($holdings as [$accountId, $securityId]) {
            $security = Security::query()->find($securityId);
            $lots = DB::table('lots')->where('account_id', $accountId)->where('security_id', $securityId)->orderBy('acquired_on')->orderBy('id')->get()
                ->filter(static fn (object $lot): bool => ! BigDecimal::of((string) $lot->quantity_open)->isZero());

            $left[] = [
                'account' => (string) Account::query()->whereKey($accountId)->value('name'),
                'symbol' => (string) $security?->symbol,
                'lots' => $lots->map(static fn (object $lot): array => [
                    'acquired' => substr((string) $lot->acquired_on, 0, 10),
                    'quantity' => (string) $lot->quantity_open,
                    'basis' => $lot->basis_open_minor === null ? null : Money::ofMinor((int) $lot->basis_open_minor)->format(),
                ])->values()->all(),
            ];
        }

        return $left;
    }
}

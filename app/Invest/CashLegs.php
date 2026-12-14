<?php

namespace App\Invest;

use App\Attachments\AttachmentService;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciledChanges;
use App\Support\KeepException;
use App\Support\Show;
use App\Transactions\TransactionService;
use Illuminate\Support\Facades\DB;

/**
 * The cash of an investment activity (Keep 0.5, plan section C, decision
 * Y16): the transactions an activity makes in its own account, so the
 * account's cash stays one ledger. They are worked out from the activity and
 * change with it; nothing else writes them.
 *
 * | Kind | Cash | Category | Trade leg |
 * |---|---|---|---|
 * | buy | money out: cost + fee | none | yes |
 * | sell | money in: proceeds - fee | none | yes |
 * | reinvested dividend | money in, then money out, the same day | Income › Dividends; none | no; yes |
 * | cash in lieu | money in: the cash paid | none | yes |
 * | trade, coin for coin, with a fee in dollars | money out: the fee | none | yes |
 * | dividend | money in | Income › Dividends | no |
 * | interest | money in | Income › Interest | no |
 * | stand-alone fee | money out | the one you choose (or none yet) | no |
 * | the rest | none | | |
 *
 * A trade's fee paid in dollars (fee_minor, plan step 8, the owner's decision
 * of December 13, 2026) is money out of the account's cash, a trade leg, so the
 * cash is not overstated; the replay already takes it off the sale's
 * proceeds, as a sale's fee is. A trade with no fee, or a fee of zero, makes no
 * cash, as section C's table says.
 *
 * A trade leg is left out of spending and money in and out, as a transfer
 * is (App\Balances\Lines): its row is marked with the activity in
 * transactions.investment_activity_id. Dividends, interest and fees are not
 * marked: they are income or spending in their categories.
 *
 * How the two tables keep in step (the mark is an indexed column, not a
 * foreign key: the activity already points at its cash, and the export
 * catalog refuses two tables that point at each other):
 * - investment_activities.transaction_id is the activity's own row: the only
 *   row of a buy, a sale, cash in lieu, a dividend, interest, a fee or a
 *   trade's fee, and the
 *   money in of a reinvested dividend;
 * - transactions.investment_activity_id is set on every trade leg and on
 *   nothing else: a buy's, a sale's, cash in lieu's and a trade fee's own row, and a
 *   reinvested dividend's money out;
 * - every row of an activity is in its account and on its date. Changing
 *   the activity changes its rows in place (so a receipt kept with one stays);
 *   removing it removes them. {@see self::problems()} lists anything out of
 *   step.
 *
 * A row's payee is written from the activity ("Buy QRTZ", "Dividend HLI";
 * interest's and a fee's memo when they have one) each time the activity
 * changes, with the symbol the security had on the activity's date (plan step
 * 8: a symbol change rewrites no row already written, and a row written
 * later for an earlier date still says the earlier symbol). A category you give a dividend's, interest's or fee's row
 * yourself stays through a change. Money that nets to zero (a sale whose fee
 * equals its proceeds) makes no row.
 */
final class CashLegs
{
    public function __construct(private readonly IncomeCategories $income) {}

    /**
     * The cash an activity makes, in order: its own row first. A leg's
     * category is "dividends", "interest", "chosen" (a stand-alone fee's) or
     * null (a trade leg's). Refused in words when an amount is missing.
     *
     * @return list<array{own: bool, trade_leg: bool, amount: int, payee: string, memo: string|null, category: string|null}>
     */
    public static function wanted(object $activity, ?string $symbol): array
    {
        $kind = ActivityKind::from((string) $activity->kind);
        $amount = $activity->amount_minor === null ? null : (int) $activity->amount_minor;
        $fee = (int) ($activity->fee_minor ?? 0);
        $memo = $activity->memo === null || trim((string) $activity->memo) === '' ? null : trim((string) $activity->memo);
        $named = static fn (string $what): string => $symbol === null ? $what : "{$what} {$symbol}";
        $leg = static fn (bool $own, bool $tradeLeg, int $cents, string $payee, ?string $category, ?string $rowMemo = null): array => [
            'own' => $own, 'trade_leg' => $tradeLeg, 'amount' => $cents, 'payee' => $payee, 'memo' => $rowMemo, 'category' => $category,
        ];

        // A buy's cost and a sale's proceeds may be zero (shares given, or sold for nothing); the rest are more than zero.
        $needs = static function (string $what, bool $zeroAllowed = false) use ($kind, $amount, $activity): int {
            if ($amount === null || $amount < 0 || ($amount === 0 && ! $zeroAllowed)) {
                throw new KeepException(sprintf('%s on %s needs %s, %s.', ucfirst(str_replace('_', ' ', $kind->value)), self::day((string) $activity->date), $what, $zeroAllowed ? 'zero or more' : 'more than zero'));
            }

            return $amount;
        };

        if ($fee < 0) {
            throw new KeepException(sprintf('%s on %s has a fee below zero. Enter the fee as a plus amount.', ucfirst(str_replace('_', ' ', $kind->value)), self::day((string) $activity->date)));
        }

        return match ($kind) {
            ActivityKind::Buy => [$leg(true, true, -($needs('its cost', true) + $fee), $named('Buy'), null, $memo)],
            ActivityKind::Sell => [$leg(true, true, $needs('its proceeds', true) - $fee, $named('Sell'), null, $memo)],
            ActivityKind::CashInLieu => [$leg(true, true, $needs('the cash paid'), $named('Cash in lieu'), null, $memo)],
            ActivityKind::ReinvestedDividend => [
                $leg(true, false, $needs('the dividend amount'), $named('Dividend').' (reinvested)', 'dividends', $memo),
                $leg(false, true, -$needs('the dividend amount'), $named('Reinvestment'), null),
            ],
            ActivityKind::Dividend => [$leg(true, false, $needs('the dividend amount'), $named('Dividend'), 'dividends', $memo)],
            ActivityKind::Interest => [$leg(true, false, $needs('the interest paid'), $memo ?? $named('Interest'), 'interest')],
            ActivityKind::Fee => [$leg(true, false, -$needs('the fee'), $memo ?? $named('Fee'), 'chosen')],
            ActivityKind::Trade => $fee > 0 ? [$leg(true, true, -$fee, $named('Trade fee'), null, $memo)] : [],
            default => [],
        };
    }

    /**
     * Make the activity's cash rows what it says, creating, changing and
     * deleting rows as needed. A category id, when given, is the one chosen
     * for a stand-alone fee's row. Called inside the activity's own database
     * transaction.
     */
    public function sync(int $activityId, ?int $categoryId = null, ?string $batch = null): void
    {
        $activity = DB::table('investment_activities')->where('id', $activityId)->first();

        if ($activity === null) {
            throw new KeepException('That investment activity is not there any more.');
        }

        $batch ??= History::batch();
        $symbol = $activity->security_id === null ? null : Securities::symbolOn((int) $activity->security_id, substr((string) $activity->date, 0, 10));
        $wanted = array_values(array_filter(self::wanted($activity, $symbol), static fn (array $leg): bool => $leg['amount'] !== 0));
        $account = Account::query()->findOrFail((int) $activity->account_id);
        $date = substr((string) $activity->date, 0, 10);

        if ($wanted !== []) {
            TransactionService::checkPlacement($account, $date);
        }

        $own = $activity->transaction_id === null ? null : Transaction::query()->find((int) $activity->transaction_id);
        $others = Transaction::query()->where('investment_activity_id', $activityId)
            ->when($own !== null, fn ($q) => $q->where('id', '!=', $own->id))
            ->orderBy('id')->get()->all();
        $kept = [];
        $ownId = null;

        foreach ($wanted as $leg) {
            $row = $leg['own'] ? $own : array_shift($others);

            if ($leg['own']) {
                $own = null;
            }

            $row = $this->write($row, $leg, $activityId, $account, $date, $categoryId, $batch);
            $kept[] = $row->id;

            if ($leg['own']) {
                $ownId = $row->id;
            }
        }

        // The activity names its own row (or none) before any row it named is deleted.
        DB::table('investment_activities')->where('id', $activityId)->update(['transaction_id' => $ownId]);

        $this->delete(array_values(array_filter([$own, ...$others], static fn (?Transaction $t): bool => $t !== null && ! in_array($t->id, $kept, true))), $batch);
    }

    /**
     * Delete an activity's cash rows and clear its own-row link, before the
     * activity itself is deleted. Called inside its database transaction.
     */
    public function forget(int $activityId, ?string $batch = null): void
    {
        $own = DB::table('investment_activities')->where('id', $activityId)->value('transaction_id');
        DB::table('investment_activities')->where('id', $activityId)->update(['transaction_id' => null]);

        $rows = Transaction::query()->where(fn ($q) => $q->where('investment_activity_id', $activityId)->when($own !== null, fn ($q) => $q->orWhere('id', (int) $own)))
            ->orderBy('id')->get()->all();

        $this->delete($rows, $batch ?? History::batch());
    }

    /**
     * What is out of step between activities and their cash, in words; an
     * empty list when nothing is: a mark naming no activity, or an activity
     * whose rows are missing, extra, in another account or on another day,
     * or of the wrong amount or mark.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $activities = DB::table('investment_activities')->orderBy('id')->get()->keyBy('id');
        $symbols = DB::table('securities')->pluck('symbol', 'id')->all();
        $rows = Transaction::query()->where(fn ($q) => $q->whereNotNull('investment_activity_id')->orWhereIn('id', $activities->pluck('transaction_id')->filter()->all()))
            ->orderBy('id')->get()->keyBy('id');

        foreach ($rows as $row) {
            if ($row->investment_activity_id !== null && ! $activities->has($row->investment_activity_id)) {
                $problems[] = "Transaction {$row->id} is marked as the cash of investment activity {$row->investment_activity_id}, which is not there.";
            }
        }

        foreach ($activities as $id => $activity) {
            $wanted = array_values(array_filter(self::wanted($activity, $activity->security_id === null ? null : ($symbols[$activity->security_id] ?? null)), static fn (array $leg): bool => $leg['amount'] !== 0));
            $own = $activity->transaction_id === null ? null : $rows->get((int) $activity->transaction_id);
            $marked = $rows->filter(static fn (Transaction $t): bool => $t->investment_activity_id === (int) $id && $t->id !== $own?->id)->values()->all();
            $have = [...($own === null ? [] : [$own]), ...$marked];
            $wantOwn = $wanted !== [] && $wanted[0]['own'];

            if ($activity->transaction_id !== null && $own === null) {
                $problems[] = "Investment activity {$id} names transaction {$activity->transaction_id}, which is not there.";
            }

            if (count($have) !== count($wanted) || ($own === null) === $wantOwn) {
                $problems[] = sprintf('Investment activity %d (%s) has %d cash row(s); it should have %d.', $id, $activity->kind, count($have), count($wanted));

                continue;
            }

            foreach ($wanted as $n => $leg) {
                $row = $have[$n];

                if ((int) $row->account_id !== (int) $activity->account_id || $row->date->format('Y-m-d') !== substr((string) $activity->date, 0, 10) || $row->amount_minor !== $leg['amount'] || $row->isTradeLeg() !== $leg['trade_leg'] || ($row->isTradeLeg() && $row->investment_activity_id !== (int) $id)) {
                    $problems[] = sprintf('Transaction %d is not the cash investment activity %d (%s) makes.', $row->id, $id, $activity->kind);
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array{own: bool, trade_leg: bool, amount: int, payee: string, memo: string|null, category: string|null}  $leg
     */
    private function write(?Transaction $row, array $leg, int $activityId, Account $account, string $date, ?int $categoryId, string $batch): Transaction
    {
        $before = $row === null ? null : TransactionService::described($row);
        $wasLeg = $row?->isTradeLeg();
        $row ??= new Transaction(['source' => Transaction::TYPED, 'payee_source' => Transaction::BY_YOU]);

        $row->account_id = $account->id;
        $row->date = $date;
        $row->amount_minor = $leg['amount'];
        $row->payee = TransactionService::payee($leg['payee']);
        $row->memo = TransactionService::memo($leg['memo']);
        $row->investment_activity_id = $leg['trade_leg'] ? $activityId : null;

        if ($leg['trade_leg']) {
            $row->category_id = null;
            $row->category_source = null;
            $row->category_rule_id = null;
        } elseif ($leg['category'] === 'chosen' && $categoryId !== null) {
            $row->category_id = $categoryId;
            $row->category_source = Transaction::BY_YOU;
        } elseif (! $row->exists || $wasLeg || $row->category_id === null) {
            // A new row, or one that was a trade leg: its category from the kind. One you gave yourself stays.
            $row->category_id = match ($leg['category']) {
                'dividends' => $this->income->dividends()->id,
                'interest' => $this->income->interest()->id,
                default => $row->category_id,
            };
            $row->category_source = $row->category_id === null ? null : Transaction::BY_YOU;
        }

        if ($row->exists && ! $row->isDirty()) {
            return $row;
        }

        $row->save();
        $after = TransactionService::described($row);

        if ($before === null) {
            History::record(Action::TRANSACTION_ADDED, 'transaction', $row->id, null, $after + ['investment_activity' => $activityId], [
                'account_id' => $row->account_id,
                'batch' => $batch,
            ]);

            return $row;
        }

        $changed = array_keys(array_filter($after, static fn ($value, $key): bool => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            History::record(Action::TRANSACTION_EDITED, 'transaction', $row->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), [
                'account_id' => $row->account_id,
                'batch' => $batch,
            ]);
            ReconciledChanges::edited($row, $before);
        }

        return $row;
    }

    /** @param  list<Transaction>  $rows */
    private function delete(array $rows, string $batch): void
    {
        if ($rows === []) {
            return;
        }

        $ids = array_map(static fn (Transaction $t): int => $t->id, $rows);
        app(AttachmentService::class)->forgetUnused(AttachmentService::hashesOf($ids));

        foreach ($rows as $row) {
            ReconciledChanges::deleting($row);
            $before = TransactionService::described($row);
            $id = $row->id;
            $row->delete();
            History::record(Action::TRANSACTION_DELETED, 'transaction', $id, $before, null, [
                'account_id' => $before['account_id'],
                'batch' => $batch,
            ]);
        }
    }

    /** "Oct 13, 2026", as the pages and the replay's refusals say a day (plan step 10's carried item); a day in another form stays as it was. */
    private static function day(string $date): string
    {
        try {
            return Show::shortDay(substr($date, 0, 10));
        } catch (\InvalidArgumentException) {
            return $date;
        }
    }
}

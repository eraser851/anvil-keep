<?php

namespace App\Transactions;

use Anvil\Core\Clock;
use App\Attachments\AttachmentService;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciledChanges;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use App\Taxes\PaymentService;
use App\Taxes\TagService;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Adding, editing and deleting transactions (plan item 5, plan decision K4).
 *
 * Every change is kept in the activity history with what it was before and
 * after. The rules:
 * - A transaction belongs to an account that is not archived, and is dated
 *   after the account's opening date: the opening balance is the balance at
 *   the end of that day, so it already includes anything on or before it.
 * - An amount of zero changes nothing and is refused.
 * - A transfer takes no category. Changing a transfer's amount changes the
 *   other side too when Keep added that side or it was typed; when both
 *   sides came from your banks' files, unlink them first.
 * - Deleting an imported transaction remembers it, so a later import shows
 *   it as a possible duplicate "deleted before" instead of bringing it back
 *   silently (mockup question KM15).
 * - The cash of an investment activity (Keep 0.5, App\Invest\CashLegs)
 *   changes only with its activity: its account, date and amount can't be
 *   changed here and it can't be deleted here. A trade leg takes no
 *   category, as a transfer takes none.
 */
final class TransactionService
{
    public function __construct(
        private readonly CategoryService $categories,
        private readonly Balances $balances,
    ) {}

    /**
     * Add a transaction typed by hand.
     *
     * @param  array<string, string>  $why  what the history adds about why it was added
     *                                      (Keep 0.4: the statement-balance helper's two balances)
     */
    public function add(
        Account $account,
        DateTimeInterface|string $date,
        Money $amount,
        string $payee,
        ?int $categoryId = null,
        ?string $memo = null,
        array $why = [],
    ): Transaction {
        $date = DateOnly::text($date);
        self::checkPlacement($account, $date);
        self::checkAmount($amount);
        $category = $this->categories->forNewUse($categoryId);

        return DB::transaction(function () use ($account, $date, $amount, $payee, $category, $memo, $why): Transaction {
            $transaction = Transaction::query()->create([
                'account_id' => $account->id,
                'date' => $date,
                'amount_minor' => $amount->minor(),
                'payee' => self::payee($payee),
                'memo' => self::memo($memo),
                'category_id' => $category?->id,
                'source' => Transaction::TYPED,
                'payee_source' => Transaction::BY_YOU,
                'category_source' => $category === null ? null : Transaction::BY_YOU,
            ]);

            History::record(Action::TRANSACTION_ADDED, 'transaction', $transaction->id, null, self::described($transaction) + $why, [
                'account_id' => $account->id,
            ]);
            // Keep 0.6 (Z4): its category's suggested tax tag, if it has one.
            app(TagService::class)->fromCategory($transaction);

            return $transaction;
        });
    }

    /**
     * Change a transaction. Only the fields given change; the history gets
     * what each was and became.
     *
     * A payee or category changed here is "yours" (plan decision V6): a rule
     * never changes it again. A split transaction's amount changes only with
     * its lines rebalanced to it ("splits", from SplitService::rebalanced()).
     *
     * @param  array{account_id?: int, date?: DateTimeInterface|string, amount?: Money, payee?: string, memo?: string|null, category_id?: int|null, splits?: list<SplitLine>, tag_lines?: array<int, list<int>>}  $changes  tag_lines (Keep 0.6): split for the first time, the lines that take each of its tax tags
     */
    public function edit(Transaction $transaction, array $changes, ?string $batch = null): Transaction
    {
        return Saving::run(function () use ($transaction, $changes, $batch): Transaction {
            $transaction->refresh();
            $before = self::described($transaction);
            $peer = $transaction->transfer_peer_id === null ? null : Transaction::query()->find($transaction->transfer_peer_id);
            self::refuseInvestmentCashChange($transaction, $changes);

            if (array_key_exists('account_id', $changes) && $changes['account_id'] !== $transaction->account_id) {
                $account = Account::query()->findOrFail($changes['account_id']);

                if ($peer !== null && $peer->account_id === $account->id) {
                    throw new KeepException('The two sides of a transfer must be in different accounts.');
                }

                // A bank id is the bank's name for one transaction in one account (Keep 0.3, fix A.10).
                $same = $transaction->fitid === null ? null : Transaction::query()->where('account_id', $account->id)
                    ->where(DB::raw('lower(fitid)'), mb_strtolower($transaction->fitid))->first();

                if ($same !== null) {
                    throw new KeepException(sprintf(
                        '%s already has a transaction with the same bank id: %s, %s on %s. It may be this same one, imported into both accounts. Delete the one that is in the wrong account instead of moving it.',
                        $account->name,
                        $same->payee,
                        $same->amount()->formatSigned(),
                        $same->date->format('M j, Y'),
                    ));
                }

                $transaction->account_id = $account->id;
            }

            if (array_key_exists('date', $changes)) {
                $transaction->date = DateOnly::text($changes['date']);
            }

            if ($transaction->isDirty(['account_id', 'date'])) {
                self::checkPlacement(Account::query()->findOrFail($transaction->account_id), $transaction->date->format('Y-m-d'));
            }

            if (array_key_exists('payee', $changes)) {
                $transaction->payee = self::payee($changes['payee']);

                if ($transaction->isDirty('payee')) {
                    $transaction->payee_source = Transaction::BY_YOU;
                    $transaction->payee_rule_id = null;
                }
            }

            $split = $transaction->splits()->exists();

            if (array_key_exists('memo', $changes)) {
                $transaction->memo = self::memo($changes['memo']);
            }

            if (array_key_exists('category_id', $changes) && $changes['category_id'] !== $transaction->category_id) {
                if ($peer !== null && $changes['category_id'] !== null) {
                    throw new KeepException('This is a transfer between your accounts, so it takes no category. Unlink it first to give it one.');
                }

                if ($split && $changes['category_id'] !== null) {
                    throw new KeepException('This transaction is split into lines, each with its own category. Undo the split to give it one category.');
                }

                $transaction->category_id = $this->categories->forNewUse($changes['category_id'])?->id;
                $transaction->category_source = $transaction->category_id === null ? null : Transaction::BY_YOU;
                $transaction->category_rule_id = null;
            }

            $peerChange = null;

            if (array_key_exists('amount', $changes) && $changes['amount']->minor() !== $transaction->amount_minor) {
                self::checkAmount($changes['amount']);

                if ($split && ! isset($changes['splits'])) {
                    throw new KeepException('This transaction is split into lines. Choose where the difference goes, so the lines add up to the new amount, before saving it.');
                }

                if ($peer !== null) {
                    if ($peer->source === Transaction::IMPORTED && $transaction->source === Transaction::IMPORTED) {
                        throw new KeepException('Both sides of this transfer came from your banks\' files, so their amounts must stay as the banks sent them. Unlink them first to change one.');
                    }

                    if ($peer->source === Transaction::IMPORTED) {
                        throw new KeepException('The other side of this transfer came from your bank\'s file, so this amount must match it. Unlink them first to change it.');
                    }

                    $peerChange = $changes['amount']->negated();
                }

                $transaction->amount_minor = $changes['amount']->minor();
            }

            if (! $transaction->isDirty()) {
                if (isset($changes['splits'])) {
                    app(SplitService::class)->split($transaction, $changes['splits'], $batch, $changes['tag_lines'] ?? null);
                }

                return $transaction;
            }

            $transaction->save();
            self::recordEdit($transaction, $before, $batch);
            ReconciledChanges::edited($transaction, $before);

            // Keep 0.6 (Z4): put in a new category, it takes that category's suggested tax tag.
            if ($transaction->category_id !== null && ($before['category_id'] ?? null) !== $transaction->category_id) {
                app(TagService::class)->fromCategory($transaction, $batch);
            }

            if (isset($changes['splits'])) {
                app(SplitService::class)->split($transaction, $changes['splits'], $batch, $changes['tag_lines'] ?? null);
            }

            if ($peer !== null && $peerChange !== null) {
                $peerBefore = self::described($peer);
                $peer->amount_minor = $peerChange->minor();
                $peer->save();
                self::recordEdit($peer, $peerBefore, $batch);
                ReconciledChanges::edited($peer, $peerBefore);
            }

            return $transaction;
        });
    }

    /**
     * Give many transactions one category at once (plan item 8). Transfers
     * and trade legs take no category and split transactions have one per
     * line, so ticked ones are left as they are and counted.
     *
     * @param  list<int>  $ids
     * @return array{changed: int, transfers: int, split: int, trade_legs: int, batch: string}
     */
    public function categorize(array $ids, ?int $categoryId): array
    {
        $batch = History::batch();

        return Saving::run(function () use ($ids, $categoryId, $batch): array {
            $category = $this->categories->forNewUse($categoryId);
            $changed = 0;
            $transfers = 0;
            $split = 0;
            $legs = 0;

            foreach (Transaction::query()->withExists('splits')->whereKey($ids)->orderBy('id')->get() as $transaction) {
                if ($transaction->isTransfer()) {
                    $transfers++;

                    continue;
                }

                if ($transaction->isTradeLeg()) {
                    $legs++;

                    continue;
                }

                if ($transaction->splits_exists) {
                    $split++;

                    continue;
                }

                if ($transaction->category_id === $category?->id) {
                    continue;
                }

                $before = self::described($transaction);
                $transaction->category_id = $category?->id;
                $transaction->category_source = $category === null ? null : Transaction::BY_YOU;
                $transaction->category_rule_id = null;
                $transaction->save();
                self::recordEdit($transaction, $before, $batch);

                if ($category !== null) {
                    app(TagService::class)->fromCategory($transaction, $batch);
                }

                $changed++;
            }

            return ['changed' => $changed, 'transfers' => $transfers, 'split' => $split, 'trade_legs' => $legs, 'batch' => $batch];
        });
    }

    /**
     * Give many transactions one payee, one memo, or both (Keep 0.3, mockup
     * question WM24), each change in the history in one batch. A null leaves
     * that field as it is.
     *
     * @param  list<int>  $ids
     */
    public function setPayeeAndMemo(array $ids, ?string $payee, ?string $memo): void
    {
        $changes = array_filter(['payee' => $payee, 'memo' => $memo], static fn (?string $v): bool => $v !== null);

        if ($changes === []) {
            return;
        }

        $batch = History::batch();

        Saving::run(function () use ($ids, $changes, $batch): void {
            foreach (Transaction::query()->whereKey($ids)->orderBy('id')->get() as $transaction) {
                $this->edit($transaction, $changes, $batch);
            }
        });
    }

    /**
     * What deleting a transaction would do, for the confirm page.
     *
     * @return array{balance_before: Money, balance_after: Money, imported: bool, other_side: string|null, attachments: list<string>, other_side_attachments: int}
     */
    public function deletePreview(Transaction $transaction): array
    {
        $account = $transaction->account;
        $before = $this->balances->current($account);
        $peer = $transaction->peer;
        $otherSideGoes = $peer !== null && $peer->source === Transaction::OTHER_SIDE;

        return [
            'balance_before' => $before,
            'balance_after' => $before->minus($transaction->amount()),
            'imported' => $transaction->isImported(),
            'other_side' => $peer === null ? null : ($otherSideGoes ? 'deleted' : 'unlinked'),
            // Keep 0.4 (X15): its files go with it, and so do the other side's when that goes too.
            'attachments' => $transaction->attachments()->pluck('original_name')->map(fn ($n): string => (string) $n)->all(),
            'other_side_attachments' => $otherSideGoes ? $peer->attachments()->count() : 0,
        ];
    }

    /**
     * Delete a transaction. The other side of a transfer goes too when Keep
     * added it; otherwise it stays, unlinked, and needs a category.
     */
    public function delete(Transaction $transaction): void
    {
        Saving::run(function () use ($transaction): void {
            $transaction->refresh();

            if ($transaction->isInvestmentCash()) {
                throw new KeepException('This is the cash of an investment activity, so it goes only with the activity. Remove or change the activity instead.');
            }

            $peer = $transaction->transfer_peer_id === null ? null : Transaction::query()->find($transaction->transfer_peer_id);

            // Keep 0.4 (X15): the attachments' rows go with the transactions (the database's
            // cascade); their stored files go once this is saved, unless another row uses them.
            $ids = [$transaction->id];

            if ($peer !== null && $peer->source === Transaction::OTHER_SIDE) {
                $ids[] = $peer->id;
            }

            app(AttachmentService::class)->forgetUnused(AttachmentService::hashesOf($ids));

            if ($peer !== null) {
                $transaction->transfer_peer_id = null;
                $transaction->save();
                $peer->transfer_peer_id = null;
                $peer->save();

                if ($peer->source === Transaction::OTHER_SIDE) {
                    $this->remove($peer, ['reason' => 'other_side_of_deleted']);
                } else {
                    History::record(Action::TRANSFER_UNLINKED, 'transaction', $peer->id, ['transfer_peer_id' => $transaction->id], ['transfer_peer_id' => null], [
                        'account_id' => $peer->account_id,
                    ]);
                }
            }

            $this->remove($transaction, $peer === null ? [] : ['transfer_peer_id' => $peer->id]);
        });
    }

    /**
     * Delete one transaction and write its history. An imported one is
     * remembered (KM15).
     *
     * @param  array<string, mixed>  $extra  added to the history's "before"
     */
    private function remove(Transaction $transaction, array $extra = []): void
    {
        if ($transaction->isImported()) {
            RememberedDeletion::query()->create([
                'account_id' => $transaction->account_id,
                'date' => $transaction->date->format('Y-m-d'),
                'amount_minor' => $transaction->amount_minor,
                'bank_text' => $transaction->bank_text,
                'fitid' => $transaction->fitid,
                'import_id' => $transaction->import_id,
                'import_line' => $transaction->import_line,
                'deleted_at' => Clock::utc(),
            ]);
        }

        ReconciledChanges::deleting($transaction);
        $files = $transaction->attachments()->pluck('original_name')->map(fn ($n): string => (string) $n)->all();
        // Keep 0.6: its tax tags go with it (the database removes them); the history keeps their names.
        $tags = app(TagService::class)->namesFor($transaction);
        $before = self::described($transaction) + $extra + ($files === [] ? [] : ['attachments' => $files]) + ($tags === [] ? [] : ['tax_tags' => $tags]);
        $id = $transaction->id;
        // Keep 0.6: a tax payment it paid stays, unlinked (the database unlinks it); its history says so.
        PaymentService::forgetTransaction($transaction);
        $transaction->delete();

        History::record(Action::TRANSACTION_DELETED, 'transaction', $id, $before, null, [
            'account_id' => $before['account_id'],
            'import_id' => $before['import_id'],
        ]);
    }

    /**
     * The cash of an investment activity keeps the activity's account, date
     * and amount (App\Invest\CashLegs changes them with the activity), and a
     * trade leg takes no category. Its payee and memo are yours to change.
     *
     * @param  array<string, mixed>  $changes
     */
    private static function refuseInvestmentCashChange(Transaction $transaction, array $changes): void
    {
        $moves = (array_key_exists('account_id', $changes) && $changes['account_id'] !== $transaction->account_id)
            || (array_key_exists('date', $changes) && DateOnly::text($changes['date']) !== $transaction->date->format('Y-m-d'))
            || (array_key_exists('amount', $changes) && $changes['amount']->minor() !== $transaction->amount_minor);

        if ($moves && $transaction->isInvestmentCash()) {
            throw new KeepException('This is the cash of an investment activity, so its account, date and amount come from the activity. Change the activity instead.');
        }

        if ($transaction->isTradeLeg() && ((array_key_exists('category_id', $changes) && $changes['category_id'] !== null) || isset($changes['splits']))) {
            throw new KeepException('This is the cash of an investment buy, sale, reinvestment or cash in lieu, so it takes no category: it is left out of spending, as a transfer is.');
        }
    }

    /**
     * Refuse a day on or before the account's opening date, and an archived account.
     */
    public static function checkPlacement(Account $account, string $day): void
    {
        if ($account->isArchived()) {
            throw new KeepException("{$account->name} is archived. Restore it to add or move transactions into it.");
        }

        if ($day <= $account->opening_date->format('Y-m-d')) {
            throw new KeepException(sprintf(
                "%s's opening balance is its balance at the end of %s, so a transaction on or before that day is already counted in it. Choose a later date, or change the opening date.",
                $account->name,
                $account->opening_date->format('F j, Y'),
            ));
        }
    }

    public static function checkAmount(Money $amount): void
    {
        if ($amount->isZero()) {
            throw new KeepException('An amount of zero changes nothing. Enter an amount more than zero.');
        }
    }

    public static function payee(string $payee): string
    {
        $payee = trim((string) preg_replace('/\s+/u', ' ', $payee));

        if ($payee === '') {
            throw new KeepException('Enter a payee: who you paid, or who paid you.');
        }

        return mb_substr($payee, 0, 255);
    }

    public static function memo(?string $memo): ?string
    {
        $memo = trim((string) $memo);

        return $memo === '' ? null : $memo;
    }

    /**
     * A transaction as the history keeps it, with the category's label at
     * the time, so "Category set to Food › Groceries" still reads right after
     * a rename.
     *
     * @return array<string, mixed>
     */
    public static function described(Transaction $transaction): array
    {
        $category = $transaction->category_id === null ? null : Category::query()->with('group')->find($transaction->category_id);

        return $transaction->snapshot() + ['category' => $category?->label()];
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private static function recordEdit(Transaction $transaction, array $before, ?string $batch): void
    {
        $after = self::described($transaction);
        $changed = array_keys(array_filter($after, static fn ($value, $key): bool => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        History::record(
            Action::TRANSACTION_EDITED,
            'transaction',
            $transaction->id,
            array_intersect_key($before, array_flip($changed)),
            array_intersect_key($after, array_flip($changed)),
            ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch],
        );
    }
}

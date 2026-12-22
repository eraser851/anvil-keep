<?php

namespace App\Transactions;

use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use App\Taxes\TagService;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transfers between your own accounts (plan decision K3): a linked pair of
 * transactions, one money out and one money in, that moves both balances
 * and never counts as spending or income (mockup question KM1).
 *
 * - Add a transfer: Keep records both sides, linked.
 * - Mark a transaction as a transfer: in the other account Keep looks for the
 *   same amount the other way within five days (config keep.transfer_match_days),
 *   not yet linked, and offers the closest (mockup question KM16); or it adds
 *   the other side. Both stay as the banks sent them.
 * - Unlink: the two become ordinary transactions again, needing categories.
 *   A side Keep added only to be the other side is deleted with the link.
 */
final class TransferService
{
    public function __construct(private readonly TransactionService $transactions) {}

    /** Add a transfer typed by hand: money out of one account and into another. */
    public function add(Account $from, Account $to, DateTimeInterface|string $date, Money $amount, ?string $memo = null): Transaction
    {
        if ($from->is($to)) {
            throw new KeepException('A transfer goes between two different accounts.');
        }

        if (! $amount->isPositive()) {
            throw new KeepException('Enter the amount that moved, more than zero.');
        }

        $date = DateOnly::text($date);
        TransactionService::checkPlacement($from, $date);
        TransactionService::checkPlacement($to, $date);

        return DB::transaction(function () use ($from, $to, $date, $amount, $memo): Transaction {
            $out = $this->transactions->add($from, $date, $amount->negated(), "Transfer to {$to->name}", null, $memo);
            $in = $this->otherSide($out, $to, null, $memo);
            $this->join($out, $in, History::batch());

            return $out->refresh();
        });
    }

    /**
     * The transactions in another account that could be the other side of
     * this one, closest in date first: the same amount the other way, within
     * the match window, not linked to anything yet.
     *
     * @return Collection<int, Transaction>
     */
    public function candidates(Transaction $transaction, Account $other): Collection
    {
        if ($other->id === $transaction->account_id) {
            return new Collection;
        }

        $days = (int) config('keep.transfer_match_days', 5);
        $date = $transaction->date;

        return Transaction::query()
            ->where('account_id', $other->id)
            ->where('amount_minor', -$transaction->amount_minor)
            ->whereNull('transfer_peer_id')
            // A split transaction can't be a transfer: it has categories (Keep 0.3, fix A.7).
            ->whereDoesntHave('splits')
            ->whereBetween('date', [$date->subDays($days)->format('Y-m-d'), $date->addDays($days)->format('Y-m-d')])
            ->get()
            ->sortBy(fn (Transaction $c): array => [abs($c->date->diffInDays($date)), $c->id])
            ->values();
    }

    /**
     * What a rule's transfer would do with a row or transaction (Keep 0.3, fix
     * A.7): link it with the closest other side that can be one, or add the
     * other side; or nothing, with the reason in plain words, when it can't
     * be a transfer. The import review shows the reason, and the import skips
     * the transfer and keeps the row.
     *
     * @return array{candidate: Transaction|null, problem: string|null}
     */
    public function forRule(int $accountId, string $date, int $amountMinor, Account $other): array
    {
        if ($other->id === $accountId) {
            return ['candidate' => null, 'problem' => 'a transfer goes between two different accounts'];
        }

        if ($other->isArchived()) {
            return ['candidate' => null, 'problem' => "{$other->name} is archived"];
        }

        if ($date <= $other->opening_date->format('Y-m-d')) {
            return ['candidate' => null, 'problem' => sprintf("%s's opening balance, on %s, already holds that day", $other->name, $other->opening_date->format('M j, Y'))];
        }

        $days = (int) config('keep.transfer_match_days', 5);
        $day = DateOnly::parse($date);
        $sides = Transaction::query()
            ->withExists('splits')
            ->where('account_id', $other->id)
            ->where('amount_minor', -$amountMinor)
            ->whereNull('transfer_peer_id')
            ->whereBetween('date', [$day->subDays($days)->format('Y-m-d'), $day->addDays($days)->format('Y-m-d')])
            ->get()
            ->sortBy(fn (Transaction $c): array => [abs($c->date->diffInDays($day)), $c->id])
            ->values();

        $free = $sides->first(fn (Transaction $c): bool => ! $c->splits_exists);

        if ($free !== null) {
            return ['candidate' => $free, 'problem' => null];
        }

        $split = $sides->first();

        if ($split !== null) {
            return ['candidate' => null, 'problem' => sprintf("%s's %s on %s is split into categories, and a transfer takes none", $other->name, $split->amount()->formatSigned(), $split->date->format('M j'))];
        }

        return ['candidate' => null, 'problem' => null];
    }

    /** Link two existing transactions as the two sides of one transfer. */
    public function link(Transaction $first, Transaction $second): Transaction
    {
        return Saving::run(function () use ($first, $second): Transaction {
            $first->refresh();
            $second->refresh();

            if ($first->account_id === $second->account_id) {
                throw new KeepException('The two sides of a transfer must be in different accounts.');
            }

            if ($first->amount_minor !== -$second->amount_minor) {
                throw new KeepException(sprintf(
                    'The two sides of a transfer must be the same amount, one out and one in: %s and %s are not.',
                    $first->amount()->formatSigned(),
                    $second->amount()->formatSigned(),
                ));
            }

            if ($first->isTransfer() || $second->isTransfer()) {
                throw new KeepException('One of them is already part of another transfer. Unlink it first.');
            }

            self::refuseInvestmentCash($first);
            self::refuseInvestmentCash($second);

            self::refuseSplit($first);
            self::refuseSplit($second);

            $this->join($first, $second, History::batch());

            return $first->refresh();
        });
    }

    /**
     * Mark a transaction as a transfer whose other side is not in Keep: Keep
     * adds the other side in the other account, on the same day.
     */
    public function markWithNewSide(Transaction $transaction, Account $other, ?string $payee = null): Transaction
    {
        return Saving::run(function () use ($transaction, $other, $payee): Transaction {
            $transaction->refresh();
            $other->refresh();

            if ($transaction->isTransfer()) {
                throw new KeepException('This is already a transfer. Unlink it first.');
            }

            if ($other->id === $transaction->account_id) {
                throw new KeepException('A transfer goes between two different accounts.');
            }

            self::refuseInvestmentCash($transaction);
            self::refuseSplit($transaction);
            TransactionService::checkPlacement($other, $transaction->date->format('Y-m-d'));
            $side = $this->otherSide($transaction, $other, $payee, null);
            $this->join($transaction, $side, History::batch());

            return $transaction->refresh();
        });
    }

    /**
     * Unlink a transfer. Both sides become ordinary transactions that need a
     * category, except a side Keep added only as the other side, which is
     * deleted.
     */
    public function unlink(Transaction $transaction): void
    {
        Saving::run(function () use ($transaction): void {
            $transaction->refresh();
            $peer = $transaction->peer;

            if ($peer === null) {
                return;
            }

            $batch = History::batch();

            foreach ([[$transaction, $peer], [$peer, $transaction]] as [$side, $other]) {
                $side->transfer_peer_id = null;
                $side->save();
                History::record(Action::TRANSFER_UNLINKED, 'transaction', $side->id, ['transfer_peer_id' => $other->id], ['transfer_peer_id' => null], [
                    'account_id' => $side->account_id,
                    'batch' => $batch,
                ]);
            }

            foreach ([$transaction, $peer] as $side) {
                if ($side->source === Transaction::OTHER_SIDE) {
                    $this->transactions->delete($side);
                }
            }
        });
    }

    /** The cash of an investment activity belongs to the activity, not to a transfer (Keep 0.5). */
    private static function refuseInvestmentCash(Transaction $transaction): void
    {
        if ($transaction->isInvestmentCash()) {
            throw new KeepException('This is the cash of an investment activity, so it can\'t be part of a transfer. Change the activity instead.');
        }
    }

    private static function refuseSplit(Transaction $transaction): void
    {
        if ($transaction->splits()->exists()) {
            throw new KeepException('This transaction is split into categories, and a transfer takes none. Undo the split first.');
        }
    }

    /** Add the other side of a transaction in another account, not yet linked. */
    private function otherSide(Transaction $transaction, Account $other, ?string $payee, ?string $memo): Transaction
    {
        $from = $transaction->account;
        $payee ??= $transaction->amount_minor < 0 ? "Transfer from {$from->name}" : "Transfer to {$from->name}";

        $side = Transaction::query()->create([
            'account_id' => $other->id,
            'date' => $transaction->date->format('Y-m-d'),
            'amount_minor' => -$transaction->amount_minor,
            'payee' => TransactionService::payee($payee),
            'memo' => TransactionService::memo($memo),
            'source' => Transaction::OTHER_SIDE,
            'payee_source' => Transaction::BY_YOU,
        ]);

        History::record(Action::TRANSACTION_ADDED, 'transaction', $side->id, null, TransactionService::described($side), [
            'account_id' => $other->id,
        ]);

        return $side;
    }

    /** Link two sides, clearing their categories (transfers take none). */
    private function join(Transaction $first, Transaction $second, string $batch): void
    {
        foreach ([[$first, $second], [$second, $first]] as [$side, $other]) {
            $before = ['transfer_peer_id' => null, 'category_id' => $side->category_id, 'category' => TransactionService::described($side)['category']];
            $side->transfer_peer_id = $other->id;
            $side->category_id = null;
            $side->category_source = null;
            $side->category_rule_id = null;
            $side->save();

            // Keep 0.6 (Z6): a transfer takes no tax tag.
            app(TagService::class)->clearForTransfer($side, $batch);

            History::record(Action::TRANSFER_LINKED, 'transaction', $side->id, $before, [
                'transfer_peer_id' => $other->id,
                'category_id' => null,
                'category' => null,
                'other_account_id' => $other->account_id,
            ], ['account_id' => $side->account_id, 'import_id' => $side->import_id, 'batch' => $batch]);
        }
    }
}

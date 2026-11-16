<?php

namespace App\Reconcile;

use Anvil\Core\Clock;
use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\ImportStatement;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Show;
use App\Transactions\TransactionService;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reconciling an account against a statement (Keep 0.3, plan decision W6;
 * mockup questions WM1 to WM7).
 *
 * - Start: the statement's end date and closing balance. One unfinished
 *   reconciliation per account; the end date comes after the last finished
 *   statement's.
 * - The list: every transaction of the account not yet reconciled and dated
 *   on or before the end date, oldest first. You tick what the statement
 *   lists; ticks are saved with a button.
 * - The figures: the statement's balance; the ticked balance, which is the
 *   last finished statement's closing balance (or the account's opening
 *   balance) plus what is ticked; and the difference.
 * - Finishing needs a difference of exactly zero. The ticked transactions
 *   are then reconciled, with the statement's end date. What isn't ticked
 *   stays outstanding for the next statement.
 * - Help with a difference lists what may be missing (App\Reconcile\Help). A
 *   transaction the statement has and Keep doesn't can be typed and ticked
 *   (WM5); Keep never makes one up to force a match.
 * - Every step is in the activity history, with the account.
 *
 * Changes to a reconciled transaction afterwards: App\Reconcile\ReconciledChanges.
 */
final class ReconciliationService
{
    /** The days before the end date that count as "near" it, and that a duplicate pair may be apart. */
    private const NEAR_DAYS = 5;

    public function __construct(private readonly TransactionService $transactions) {}

    /** The account's unfinished reconciliation, if there is one. */
    public function open(Account $account): ?Reconciliation
    {
        return Reconciliation::query()->where('account_id', $account->id)->where('state', Reconciliation::OPEN)->first();
    }

    /** The account's finished reconciliations, newest statement first. */
    public function finished(Account $account): Collection
    {
        return Reconciliation::query()->where('account_id', $account->id)->where('state', Reconciliation::FINISHED)
            ->orderByDesc('statement_date')->orderByDesc('id')->get();
    }

    /** The finished statement before a day (or the latest), if any. */
    public function lastFinished(Account $account, ?string $before = null): ?Reconciliation
    {
        return Reconciliation::query()->where('account_id', $account->id)->where('state', Reconciliation::FINISHED)
            ->when($before !== null, fn ($q) => $q->where('statement_date', '<', $before))
            ->orderByDesc('statement_date')->orderByDesc('id')->first();
    }

    /**
     * The balance the last import of the account carried (an OFX or QFX
     * file's), offered when starting (WM2): never filled in without asking.
     *
     * @return array{balance: Money, date: string, file: string, imported_at: DateTimeInterface}|null
     */
    public function lastImportBalance(Account $account): ?array
    {
        $statement = ImportStatement::query()
            ->where('account_id', $account->id)
            ->whereNotNull('ledger_balance_minor')
            ->whereNotNull('ledger_date')
            ->whereHas('import', fn ($q) => $q->whereNull('undone_at'))
            ->with('import')
            ->orderByDesc('ledger_date')
            ->orderByDesc('id')
            ->first();

        if ($statement === null) {
            return null;
        }

        $date = DateOnly::text($statement->ledger_date);
        $last = $this->lastFinished($account);

        if ($last !== null && $date <= $last->statement_date->format('Y-m-d')) {
            return null;
        }

        return [
            'balance' => Money::ofMinor((int) $statement->ledger_balance_minor),
            'date' => $date,
            'file' => $statement->import->file_name,
            'imported_at' => $statement->import->imported_at,
        ];
    }

    /**
     * Start reconciling a statement.
     *
     * @param  Money  $closing  in Keep's sign (a card's amount owed is minus)
     */
    public function start(Account $account, DateTimeInterface|string $date, Money $closing): Reconciliation
    {
        $date = DateOnly::text($date);

        return DB::transaction(function () use ($account, $date, $closing): Reconciliation {
            $open = $this->open($account);

            if ($open !== null) {
                throw new KeepException(sprintf('The reconciliation of %s\'s statement of %s isn\'t finished. Resume it, or start again.', $account->name, Show::day($open->statement_date)));
            }

            $this->checkDate($account, $date, null);

            $reconciliation = Reconciliation::query()->create([
                'account_id' => $account->id,
                'statement_date' => $date,
                'closing_balance_minor' => $closing->minor(),
                'state' => Reconciliation::OPEN,
                'started_at' => Clock::utc(),
            ]);

            History::record(Action::RECONCILIATION_STARTED, 'reconciliation', $reconciliation->id, null, [
                'statement_date' => $date,
                'closing_balance' => $closing->toPlainString(),
            ], ['account_id' => $account->id]);

            return $reconciliation;
        });
    }

    /** Type the statement's end date or closing balance again, while it is open (a balance typed wrong, say). */
    public function changeStatement(Reconciliation $reconciliation, DateTimeInterface|string $date, Money $closing): Reconciliation
    {
        $date = DateOnly::text($date);

        return DB::transaction(function () use ($reconciliation, $date, $closing): Reconciliation {
            $reconciliation->refresh();
            self::mustBeOpen($reconciliation);
            $this->checkDate($reconciliation->account, $date, $reconciliation);

            $before = ['statement_date' => $reconciliation->statement_date->format('Y-m-d'), 'closing_balance' => $reconciliation->closingBalance()->toPlainString()];
            $after = ['statement_date' => $date, 'closing_balance' => $closing->toPlainString()];

            if ($before === $after) {
                return $reconciliation;
            }

            $reconciliation->statement_date = $date;
            $reconciliation->closing_balance_minor = $closing->minor();
            $reconciliation->save();

            // Ticks on rows now after the end date come off: they are no longer on the list.
            Transaction::query()->where('reconciliation_id', $reconciliation->id)->whereNull('reconciled_on')->where('date', '>', $date)
                ->update(['reconciliation_id' => null]);

            History::record(Action::RECONCILIATION_EDITED, 'reconciliation', $reconciliation->id, $before, $after, ['account_id' => $reconciliation->account_id]);

            return $reconciliation;
        });
    }

    /**
     * The working list: every transaction of the account not yet reconciled
     * and dated on or before the end date, oldest first.
     *
     * @return Collection<int, Transaction>
     */
    public function rows(Reconciliation $reconciliation): Collection
    {
        return Transaction::query()
            ->where('account_id', $reconciliation->account_id)
            ->whereNull('reconciled_on')
            ->where('date', '<=', $reconciliation->statement_date->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNull('reconciliation_id')->orWhere('reconciliation_id', $reconciliation->id))
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }

    /** Where the ticked balance starts: the last finished statement's closing balance, or the account's opening balance. */
    public function startBalance(Reconciliation $reconciliation): Money
    {
        $previous = $this->lastFinished($reconciliation->account, $reconciliation->statement_date->format('Y-m-d'));

        return $previous?->closingBalance() ?? $reconciliation->account->openingBalance();
    }

    /** The previous finished statement, or null when this one starts from the opening balance. */
    public function previous(Reconciliation $reconciliation): ?Reconciliation
    {
        return $this->lastFinished($reconciliation->account, $reconciliation->statement_date->format('Y-m-d'));
    }

    public function figures(Reconciliation $reconciliation): Figures
    {
        $ticked = Transaction::query()->where('reconciliation_id', $reconciliation->id);
        $sum = Balances::cents((clone $ticked)->sum('amount_minor'));
        $start = $this->startBalance($reconciliation);
        $listed = $reconciliation->isOpen() ? $this->rows($reconciliation)->count() : $ticked->count();

        return new Figures($reconciliation->closingBalance(), $start, $start->plus($sum), (clone $ticked)->count(), $listed);
    }

    /**
     * Save the ticks: the listed transactions given are ticked, the other
     * listed ones not.
     *
     * @param  list<int>  $ids
     * @return array{ticked: int, unticked: int}
     */
    public function saveTicks(Reconciliation $reconciliation, array $ids): array
    {
        return DB::transaction(function () use ($reconciliation, $ids): array {
            $reconciliation->refresh();
            self::mustBeOpen($reconciliation);

            $rows = $this->rows($reconciliation);
            $wanted = array_values(array_intersect($rows->modelKeys(), array_map('intval', $ids)));
            $now = $rows->where('reconciliation_id', $reconciliation->id)->modelKeys();
            $tick = array_values(array_diff($wanted, $now));
            $untick = array_values(array_diff($now, $wanted));

            foreach (array_chunk($tick, 500) as $chunk) {
                Transaction::query()->whereKey($chunk)->update(['reconciliation_id' => $reconciliation->id]);
            }

            foreach (array_chunk($untick, 500) as $chunk) {
                Transaction::query()->whereKey($chunk)->update(['reconciliation_id' => null]);
            }

            if ($tick !== [] || $untick !== []) {
                $figures = $this->figures($reconciliation);
                History::record(Action::RECONCILIATION_TICKED, 'reconciliation', $reconciliation->id, null, [
                    'statement_date' => $reconciliation->statement_date->format('Y-m-d'),
                    'ticked' => $tick,
                    'unticked' => $untick,
                    'ticked_count' => $figures->tickedCount,
                    'difference' => $figures->difference()->toPlainString(),
                ], ['account_id' => $reconciliation->account_id]);
            }

            return ['ticked' => count($tick), 'unticked' => count($untick)];
        });
    }

    /**
     * A transaction the statement has and Keep doesn't (a fee, interest),
     * typed by the person, added and ticked (WM5).
     */
    public function addMissing(Reconciliation $reconciliation, DateTimeInterface|string $date, Money $amount, string $payee, ?int $categoryId = null, ?string $memo = null): Transaction
    {
        $date = DateOnly::text($date);

        return DB::transaction(function () use ($reconciliation, $date, $amount, $payee, $categoryId, $memo): Transaction {
            $reconciliation->refresh();
            self::mustBeOpen($reconciliation);

            if ($date > $reconciliation->statement_date->format('Y-m-d')) {
                throw new KeepException(sprintf('This statement ends on %s, so what it lists is dated on or before that day.', Show::day($reconciliation->statement_date)));
            }

            $transaction = $this->transactions->add($reconciliation->account, $date, $amount, $payee, $categoryId, $memo);
            $transaction->reconciliation_id = $reconciliation->id;
            $transaction->saveQuietly();

            History::record(Action::RECONCILIATION_ADDED, 'reconciliation', $reconciliation->id, null, [
                'statement_date' => $reconciliation->statement_date->format('Y-m-d'),
                'transaction_id' => $transaction->id,
                'payee' => $transaction->payee,
                'date' => $date,
                'amount' => $amount->toPlainString(),
            ], ['account_id' => $reconciliation->account_id]);

            return $transaction;
        });
    }

    /** Finish: only at a difference of exactly zero. The ticked transactions are reconciled with the statement's date. */
    public function finish(Reconciliation $reconciliation): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation): Reconciliation {
            $reconciliation->refresh();
            self::mustBeOpen($reconciliation);
            $figures = $this->figures($reconciliation);

            if (! $figures->matches()) {
                throw new KeepException(sprintf('The difference is %s. Finishing needs a difference of exactly %s.', $figures->difference()->format(), Money::zero()->format()));
            }

            $date = $reconciliation->statement_date->format('Y-m-d');
            Transaction::query()->where('reconciliation_id', $reconciliation->id)->update(['reconciled_on' => $date]);

            $reconciliation->state = Reconciliation::FINISHED;
            $reconciliation->finished_at = Clock::utc();
            $reconciliation->changed_at = null;
            $reconciliation->changed_transaction_id = null;
            $reconciliation->save();

            History::record(Action::RECONCILIATION_FINISHED, 'reconciliation', $reconciliation->id, null, [
                'statement_date' => $date,
                'closing_balance' => $reconciliation->closingBalance()->toPlainString(),
                'transactions' => $figures->tickedCount,
            ], ['account_id' => $reconciliation->account_id]);

            return $reconciliation;
        });
    }

    /** "Start again": the unfinished one is set aside and its ticks cleared; the history keeps it. */
    public function discard(Reconciliation $reconciliation): void
    {
        DB::transaction(function () use ($reconciliation): void {
            $reconciliation->refresh();
            self::mustBeOpen($reconciliation);

            $before = [
                'statement_date' => $reconciliation->statement_date->format('Y-m-d'),
                'closing_balance' => $reconciliation->closingBalance()->toPlainString(),
                'ticked' => Transaction::query()->where('reconciliation_id', $reconciliation->id)->count(),
            ];

            Transaction::query()->where('reconciliation_id', $reconciliation->id)->update(['reconciliation_id' => null, 'reconciled_on' => null]);
            $id = $reconciliation->id;
            $account = $reconciliation->account_id;
            $reconciliation->delete();

            History::record(Action::RECONCILIATION_DISCARDED, 'reconciliation', $id, $before, null, ['account_id' => $account]);
        });
    }

    /** Open a finished statement to reconcile it again (after it changed since, say). Its ticks stay. */
    public function reopen(Reconciliation $reconciliation): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation): Reconciliation {
            $reconciliation->refresh();

            if (! $reconciliation->isFinished()) {
                return $reconciliation;
            }

            $open = $this->open($reconciliation->account);

            if ($open !== null) {
                throw new KeepException(sprintf('The reconciliation of the statement of %s isn\'t finished. Finish it, or start again, first.', Show::day($open->statement_date)));
            }

            Transaction::query()->where('reconciliation_id', $reconciliation->id)->update(['reconciled_on' => null]);
            $reconciliation->state = Reconciliation::OPEN;
            $reconciliation->finished_at = null;
            $reconciliation->save();

            History::record(Action::RECONCILIATION_REOPENED, 'reconciliation', $reconciliation->id, null, [
                'statement_date' => $reconciliation->statement_date->format('Y-m-d'),
            ], ['account_id' => $reconciliation->account_id]);

            return $reconciliation;
        });
    }

    /** What may be missing when the difference isn't zero (WM4). */
    public function help(Reconciliation $reconciliation): Help
    {
        $figures = $this->figures($reconciliation);
        $difference = $figures->difference()->minor();
        $rows = $this->rows($reconciliation);
        $ticked = $rows->filter(fn (Transaction $t): bool => $t->reconciliation_id === $reconciliation->id)->values()->all();
        $unticked = $rows->filter(fn (Transaction $t): bool => $t->reconciliation_id !== $reconciliation->id)->values()->all();
        $end = $reconciliation->statement_date;

        $equal = [];

        foreach ($ticked as $t) {
            if ($difference !== 0 && -$t->amount_minor === $difference) {
                $equal[] = ['transaction' => $t, 'ticked' => true];
            }
        }

        foreach ($unticked as $t) {
            if ($difference !== 0 && $t->amount_minor === $difference) {
                $equal[] = ['transaction' => $t, 'ticked' => false];
            }
        }

        $duplicates = [];

        for ($a = 0; $a < count($ticked); $a++) {
            for ($b = $a + 1; $b < count($ticked); $b++) {
                if ($difference !== 0 && $ticked[$a]->amount_minor === $ticked[$b]->amount_minor && -$ticked[$a]->amount_minor === $difference
                    && abs($ticked[$a]->date->diffInDays($ticked[$b]->date)) <= self::NEAR_DAYS) {
                    $duplicates[] = [$ticked[$a], $ticked[$b]];
                }
            }
        }

        $swapped = null;
        $balanceMayBe = null;

        if ($difference !== 0 && $difference % 9 === 0) {
            $swapped = [];

            foreach ($ticked as $t) {
                foreach (self::swaps($t->amount_minor) as $other) {
                    if ($other - $t->amount_minor === $difference) {
                        $swapped[] = ['transaction' => $t, 'may_say' => Money::ofMinor($other)];
                    }
                }
            }

            foreach (self::swaps($reconciliation->closing_balance_minor) as $other) {
                if ($other === $figures->ticked->minor()) {
                    $balanceMayBe = Money::ofMinor($other);
                }
            }
        }

        $near = array_values(array_filter($unticked, fn (Transaction $t): bool => $t->date->diffInDays($end) < self::NEAR_DAYS));

        return new Help($figures->difference(), $equal, $duplicates, $swapped, $reconciliation->closingBalance(), $balanceMayBe, $near);
    }

    /**
     * The statements of an account, for its page: each finished one with its
     * closing balance and count, newest first, and whether it changed since
     * (and by how much it no longer adds up).
     *
     * @return list<array{reconciliation: Reconciliation, count: int, off: Money}>
     */
    public function statements(Account $account): array
    {
        $list = [];

        foreach ($this->finished($account) as $reconciliation) {
            $figures = $this->figures($reconciliation);
            $list[] = ['reconciliation' => $reconciliation, 'count' => $figures->tickedCount, 'off' => $figures->difference()];
        }

        return $list;
    }

    /** How many of the account's transactions are not reconciled yet. */
    public function notReconciled(Account $account): int
    {
        return Transaction::query()->where('account_id', $account->id)->whereNull('reconciled_on')->count();
    }

    /**
     * Every account's unfinished reconciliation, for Home (WM6, WM13).
     *
     * @return Collection<int, Reconciliation>
     */
    public function unfinished(): Collection
    {
        return Reconciliation::query()->where('state', Reconciliation::OPEN)->with('account')->orderBy('started_at')->orderBy('id')->get();
    }

    /** What a card or loan statement prints (the amount owed, plus) as Keep's balance (minus), WM1. */
    public static function fromStatement(Account $account, Money $typed): Money
    {
        return self::printsOwed($account) ? $typed->negated() : $typed;
    }

    /** Keep's balance as the statement prints it. */
    public static function asStatement(Account $account, Money $balance): Money
    {
        return self::printsOwed($account) ? $balance->negated() : $balance;
    }

    /** A card's or a loan's statement prints what you owe as a plus amount. */
    public static function printsOwed(Account $account): bool
    {
        return in_array($account->kind->value, ['credit', 'loan'], true);
    }

    // ---------------------------------------------------------------------

    private static function mustBeOpen(Reconciliation $reconciliation): void
    {
        if (! $reconciliation->isOpen()) {
            throw new KeepException(sprintf('The statement of %s is already reconciled. To change it, reconcile it again from the account\'s page.', Show::day($reconciliation->statement_date)));
        }
    }

    /** A statement's end date: after the opening date and the last finished statement, and before the next one. */
    private function checkDate(Account $account, string $date, ?Reconciliation $self): void
    {
        if ($date <= $account->opening_date->format('Y-m-d')) {
            throw new KeepException(sprintf('%s\'s opening balance is its balance at the end of %s, so a statement to reconcile ends after that day.', $account->name, Show::day($account->opening_date)));
        }

        $finished = Reconciliation::query()->where('account_id', $account->id)->where('state', Reconciliation::FINISHED)
            ->when($self !== null, fn ($q) => $q->whereKeyNot($self->id));

        // A new statement comes after every finished one; one opened again stays between its neighbours.
        $at = $self?->statement_date->format('Y-m-d');
        $previous = (clone $finished)->when($at !== null, fn ($q) => $q->where('statement_date', '<', $at))->orderByDesc('statement_date')->first();
        $next = $at === null ? null : (clone $finished)->where('statement_date', '>', $at)->orderBy('statement_date')->first();

        if ($previous !== null && $date <= $previous->statement_date->format('Y-m-d')) {
            throw new KeepException(sprintf('%s is already reconciled to %s. Choose a statement that ends after that day.', $account->name, Show::day($previous->statement_date)));
        }

        if ($next !== null && $date >= $next->statement_date->format('Y-m-d')) {
            throw new KeepException(sprintf('The next statement, of %s, is already reconciled. Choose a day before it.', Show::day($next->statement_date)));
        }
    }

    /**
     * Every amount made by swapping two neighbouring digits of one, in cents:
     * 318422 gives 134822, 381422, 314822, 318242 and 318422's others.
     *
     * @return list<int>
     */
    private static function swaps(int $amount): array
    {
        $digits = (string) abs($amount);
        $out = [];

        for ($k = 0; $k + 1 < strlen($digits); $k++) {
            if ($digits[$k] === $digits[$k + 1]) {
                continue;
            }

            $swapped = substr($digits, 0, $k).$digits[$k + 1].$digits[$k].substr($digits, $k + 2);
            $out[] = ($amount < 0 ? -1 : 1) * (int) $swapped;
        }

        return $out;
    }
}

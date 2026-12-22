<?php

namespace App\Imports;

use Anvil\Core\Clock;
use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Attachments\AttachmentService;
use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Imports\Apps\AppReader;
use App\Imports\Apps\AppSource;
use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\CsvGuesser;
use App\Imports\Csv\CsvReader;
use App\Imports\Csv\CsvRows;
use App\Imports\Ofx\OfxAccountRef;
use App\Imports\Ofx\OfxReader;
use App\Imports\Ofx\OfxStatement;
use App\Models\Account;
use App\Models\AccountOfxId;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\CsvMapping;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\ImportStatement;
use App\Models\RememberedDeletion;
use App\Models\Transaction;
use App\Money\Currency;
use App\Money\Money;
use App\Payees\TidyNames;
use App\Reconcile\ReconciledChanges;
use App\Rules\RuleDecision;
use App\Rules\RuleService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use App\Taxes\PaymentService;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Importing a statement file you downloaded (plan decision K6).
 *
 * 1. preview(): reads the file and shows what would happen, changing
 *    nothing. For a CSV file it uses the account's saved columns when they
 *    fit, and otherwise Keep's guess, which the column step shows (KM7,
 *    KM8). For an OFX or QFX file each account in it is matched by its
 *    remembered bank ids, or a match is suggested by bank and last four
 *    digits, or you choose one, add a new one or skip it (KM11). Every row is
 *    sorted by DuplicateFinder. The bank's own balance is set beside Keep's
 *    (KM12).
 * 2. commit(): does the same again, inside one database transaction, and
 *    saves it: the transactions, every row's outcome, the counts, the saved
 *    columns, the remembered ids and the history.
 * 3. keepAfterAll(): a skipped possible duplicate can be kept later (KM9).
 * 4. undoPreview() and undo(): an import is undone as a whole, at any time,
 *    with counts of what changed since (KM13).
 *
 * Keep 0.2: each new transaction's payee is the bank's text tidied (plan
 * decision V5, unless the household turned it off; the bank's text is kept),
 * then the rules set what they say (V6), and once every row is in, the
 * transfers a rule asks for and the suggested ones you ticked are made (V7).
 */
final class ImportService
{
    /** @var list<array{transaction: Transaction, decision: RuleDecision}> transfers the rules asked for in this import */
    private array $ruleTransfers = [];

    /** @var array<int, Transaction> the new transactions of this import, by row number */
    private array $added = [];

    public function __construct(
        private readonly DuplicateFinder $duplicates,
        private readonly Balances $balances,
        private readonly AccountService $accounts,
        private readonly TransactionService $transactions,
        private readonly RuleService $rules,
        private readonly HouseholdSettings $settings,
    ) {}

    /** What importing the file would do. Nothing is saved. */
    public function preview(ImportRequest $request): ImportPreview
    {
        $hash = hash('sha256', $request->bytes);
        $before = Import::query()->statementFiles()->where('file_hash', $hash)->whereNull('undone_at')->orderByDesc('id')->first();
        $source = $this->appSource($request);
        $preview = match (true) {
            $source !== null => $this->previewApp($request, $hash, $source),
            $this->isOfx($request->bytes, $request->fileName) => $this->previewOfx($request, $hash),
            default => $this->previewCsv($request, $hash),
        };

        if ($before === null) {
            return $preview;
        }

        $notes = $preview->notes;
        array_unshift($notes, sprintf(
            'You imported this same file on %s. Rows that are already in Keep show as already there or as possible duplicates.',
            $before->imported_at->format('M j, Y'),
        ));

        return new ImportPreview($preview->fileName, $preview->fileHash, $preview->fileSize, $preview->format, $preview->formatVersion, $preview->formatLabel, $preview->institution, $preview->statements, $preview->problems, $notes, $before, $preview->columns, $preview->columnsStatus, $preview->columnsNote, $preview->dateReason, $preview->amountReason, $preview->encoding, $preview->app);
    }

    /**
     * The other app a file comes from (Keep 0.3, W10): the one chosen, or QIF
     * and Keep's own export recognized by what the file holds; null for a
     * bank's file.
     */
    public function appSource(ImportRequest $request): ?string
    {
        if (AppSource::isApp($request->source)) {
            return $request->source;
        }

        return $this->isOfx($request->bytes, $request->fileName) ? null : AppReader::detect($request->bytes, $request->fileName);
    }

    /**
     * Import the file as previewed, all or nothing.
     *
     * @throws KeepException when something must be settled first (the preview's problems)
     */
    public function commit(ImportRequest $request): Import
    {
        return Saving::run(function () use ($request): Import {
            // Claimed first (Keep 0.3): a second submit of the same review finds it taken.
            $import = $this->claim($request);
            $preview = $this->preview($request);

            if (! $preview->canImport()) {
                throw new KeepException(implode(' ', $preview->problems));
            }

            $counts = [
                'row_count' => $preview->rowCount(),
                'added_count' => $preview->count(RowStatus::ADDED, RowStatus::DUPLICATE_KEPT),
                'duplicate_count' => $preview->count(RowStatus::DUPLICATE_SKIPPED, RowStatus::DUPLICATE_KEPT),
                'skipped_count' => $preview->count(RowStatus::DUPLICATE_SKIPPED),
                'already_count' => $preview->count(RowStatus::ALREADY),
                'unreadable_count' => $preview->count(RowStatus::UNREADABLE),
                'before_opening_count' => $preview->count(RowStatus::BEFORE_OPENING),
                'account_skipped_count' => $preview->count(RowStatus::ACCOUNT_SKIPPED),
            ];

            $import->fill([
                'file_name' => mb_substr($request->fileName, 0, 255),
                'file_hash' => $preview->fileHash,
                'file_size' => $preview->fileSize,
                'format' => $preview->format,
                'format_version' => $preview->formatVersion,
                'institution' => $preview->institution === null ? null : mb_substr($preview->institution, 0, 100),
                'account_id' => in_array($preview->format, ['csv', 'qif'], true) ? $preview->statements[0]->account?->id : null,
                'csv_mapping' => $preview->columns === null ? null : json_encode($preview->columns->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ] + $counts)->save();

            $this->ruleTransfers = [];
            $this->added = [];

            foreach ($preview->statements as $statement) {
                $this->saveStatement($import, $statement, $request);
            }

            $this->makeTransfers($request);
            $this->makeAppTransfers($request);

            if ($preview->columns !== null && $request->rememberColumns) {
                $this->saveColumns($preview->statements[0]->account, $preview->columns);
            }

            History::record(Action::IMPORT_COMMITTED, 'import', $import->id, null, [
                'file_name' => $import->file_name,
                'format' => $import->format,
                'accounts' => array_values(array_filter(array_map(static fn (ImportStatement $s): ?int => $s->account_id, $import->statements()->get()->all()))),
                'matched_count' => $preview->count(RowStatus::MATCHED),
            ] + $counts, ['import_id' => $import->id, 'account_id' => $import->account_id]);

            return $import->refresh();
        });
    }

    /**
     * The import's own row, made before anything else is saved (Keep 0.3,
     * fix A.8). With the waiting file's name it can be made once only: the
     * column is unique, so a second submit of the same review, even one
     * running at the same moment on MySQL or MariaDB, is refused here and
     * inserts nothing.
     *
     * @throws KeepException when that file was already imported
     */
    private function claim(ImportRequest $request): Import
    {
        $token = $request->pendingToken;
        $done = $token === null ? null : Import::query()->where('pending_token', $token)->first();

        if ($done !== null) {
            throw self::alreadyImported($done);
        }

        try {
            return Import::query()->create([
                'file_name' => mb_substr($request->fileName, 0, 255),
                'file_hash' => hash('sha256', $request->bytes),
                'file_size' => strlen($request->bytes),
                'format' => $this->isOfx($request->bytes, $request->fileName) ? 'ofx' : 'csv',
                'pending_token' => $token,
                'user_id' => auth()->id(),
                'imported_at' => Clock::utc(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw self::alreadyImported(Import::query()->where('pending_token', $token)->first());
        }
    }

    private static function alreadyImported(?Import $import): KeepException
    {
        return new KeepException($import === null
            ? 'This file was already imported. Nothing was imported twice.'
            : sprintf('This file was already imported, on %s. Nothing was imported twice.', $import->imported_at->format('M j, Y')));
    }

    /**
     * Import a skipped row anyway (KM9; Keep 0.3, W2): a possible duplicate,
     * or a row whose bank id was already in Keep. It becomes a transaction of
     * the same import.
     */
    public function keepAfterAll(ImportRow $row): Transaction
    {
        return Saving::run(function () use ($row): Transaction {
            $row->refresh();
            $import = $row->import;
            self::statementOnly($import);

            if ($import->isUndone()) {
                throw new KeepException('This import was undone, so its rows can no longer be kept. Import the file again instead.');
            }

            if (! in_array($row->status, [RowStatus::DUPLICATE_SKIPPED, RowStatus::ALREADY], true)) {
                throw new KeepException('Only a row that was skipped can be imported anyway.');
            }

            $was = $row->status;

            $account = $row->account ?? throw new KeepException('The account this row was for no longer exists.');
            TransactionService::checkPlacement($account, $row->date->format('Y-m-d'));

            $transaction = $this->addTransaction($account, $import, $row->line, $row->date->format('Y-m-d'), $row->amount(), $row->bank_text, $row->memo, $this->freeFitid($account, $row->fitid, []));
            $row->status = RowStatus::DUPLICATE_KEPT;
            $row->transaction_id = $transaction->id;
            $row->save();

            if ($row->duplicate_deletion_id !== null) {
                RememberedDeletion::query()->whereKey($row->duplicate_deletion_id)->delete();
            }

            if ($was === RowStatus::ALREADY) {
                $import->already_count = max(0, $import->already_count - 1);
            } else {
                $import->skipped_count = max(0, $import->skipped_count - 1);
            }

            $import->added_count++;
            $import->save();

            History::record(Action::IMPORT_ROW_KEPT, 'import', $import->id, ['status' => $was, 'line' => $row->line], [
                'status' => RowStatus::DUPLICATE_KEPT,
                'line' => $row->line,
                'transaction_id' => $transaction->id,
            ], ['import_id' => $import->id, 'account_id' => $account->id]);

            return $transaction;
        });
    }

    /** What undoing an import would do, for the confirm page (KM13). */
    public function undoPreview(Import $import): UndoPreview
    {
        $transactions = $import->transactions()->with(['peer.account', 'account'])->get();
        $balances = [];
        $otherSides = [];
        $unlinked = [];

        foreach ($transactions as $transaction) {
            $peer = $transaction->peer;

            if ($peer !== null && $peer->import_id !== $import->id) {
                if ($peer->source === Transaction::OTHER_SIDE) {
                    $otherSides[] = $peer;
                } else {
                    $unlinked[] = $peer;
                }
            }
        }

        foreach ([...$transactions->all(), ...$otherSides] as $removed) {
            $id = $removed->account_id;
            $balances[$id] ??= ['account' => $removed->account, 'before' => $this->balances->current($removed->account), 'change' => Money::zero()];
            $balances[$id]['change'] = $balances[$id]['change']->minus($removed->amount());
        }

        $added = $import->rows()->whereIn('status', [RowStatus::ADDED, RowStatus::DUPLICATE_KEPT])->count();

        return new UndoPreview(
            $import,
            $transactions->count(),
            array_values(array_map(static fn (array $b): array => ['account' => $b['account'], 'before' => $b['before'], 'after' => $b['before']->plus($b['change'])], $balances)),
            $transactions->filter(fn (Transaction $t): bool => $t->category_id !== null)->count(),
            $transactions->filter(fn (Transaction $t): bool => $t->payeeSetBy() === Transaction::BY_YOU)->count(),
            $transactions->filter(fn (Transaction $t): bool => $t->isTransfer())->count(),
            $otherSides,
            $unlinked,
            max(0, $added - $transactions->count()),
            // Keep 0.4 (X15): files attached to what goes, which go with it.
            Attachment::query()->whereIn('transaction_id', [...$transactions->modelKeys(), ...array_map(fn (Transaction $t): int => $t->id, $otherSides)])->count(),
        );
    }

    /**
     * Undo an import as a whole (KM13): its transactions go, with any other
     * side of a transfer that Keep added for them. Other sides from another
     * import, or typed by hand, stay, unlinked, and need a category. Nothing
     * typed by hand is removed. The import stays in the list, marked undone,
     * and the history records the undo.
     */
    public function undo(Import $import): UndoPreview
    {
        return Saving::run(function () use ($import): UndoPreview {
            $import->refresh();
            self::statementOnly($import);

            if ($import->isUndone()) {
                throw new KeepException('This import was already undone on '.$import->undone_at->format('M j, Y').'.');
            }

            $summary = $this->undoPreview($import);
            $batch = History::batch();
            $removed = [];
            // Keep 0.4 (X15): the attachments of what goes go with it (the database's cascade);
            // their stored files once this is saved, unless another row uses them.
            $attachments = app(AttachmentService::class);
            $attachments->forgetUnused(AttachmentService::hashesOf([
                ...$import->transactions()->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                ...array_map(fn (Transaction $t): int => $t->id, $summary->otherSidesRemoved),
            ]));

            foreach ($import->transactions()->orderBy('id')->get() as $transaction) {
                $peer = $transaction->peer;

                if ($peer !== null && $peer->import_id !== $import->id) {
                    $transaction->transfer_peer_id = null;
                    $transaction->save();
                    $peer->transfer_peer_id = null;
                    $peer->save();

                    if ($peer->source === Transaction::OTHER_SIDE) {
                        $removed[] = TransactionService::described($peer) + ['id' => $peer->id];
                        ReconciledChanges::deleting($peer);
                        PaymentService::forgetTransaction($peer);
                        $peer->delete();
                    } else {
                        History::record(Action::TRANSFER_UNLINKED, 'transaction', $peer->id, ['transfer_peer_id' => $transaction->id], ['transfer_peer_id' => null], [
                            'account_id' => $peer->account_id,
                            'import_id' => $import->id,
                            'batch' => $batch,
                        ]);
                    }
                }

                $removed[] = TransactionService::described($transaction) + ['id' => $transaction->id];
                // A reconciled one marks its statement "Changed since" (Keep 0.3, W6).
                ReconciledChanges::deleting($transaction);
                // Keep 0.6: a tax payment it paid stays, unlinked; its history says so.
                PaymentService::forgetTransaction($transaction);
            }

            // Transactions typed by hand that this import matched (W4) go back to how you typed them.
            $unmatched = $this->unmatch($import, $batch);

            // Both sides of a transfer can belong to this import: unlink first, then delete.
            $import->transactions()->update(['transfer_peer_id' => null]);
            $import->transactions()->delete();

            $import->undone_at = Clock::utc();
            $import->undone_by = auth()->id();
            $import->removed_count = $summary->transactionCount;
            $import->save();

            History::record(Action::IMPORT_UNDONE, 'import', $import->id, ['transactions' => $removed], [
                'removed' => $summary->transactionCount,
                'categorized_since' => $summary->categorized,
                'renamed_since' => $summary->renamed,
                'transfers' => $summary->transfers,
                'other_sides_removed' => count($summary->otherSidesRemoved),
                'other_sides_unlinked' => count($summary->otherSidesUnlinked),
                'unmatched' => $unmatched,
            ] + ($summary->attachments > 0 ? ['attachments_removed' => $summary->attachments] : []), ['import_id' => $import->id, 'account_id' => $import->account_id, 'batch' => $batch]);

            return $summary;
        });
    }

    /** An investment activity file is undone through the activity service (Keep 0.5), not here. */
    private static function statementOnly(Import $import): void
    {
        if ($import->isActivityFile()) {
            throw new KeepException('That is an investment activity file. Undo it from Plan › Investments › Activity › Imports.');
        }
    }

    /**
     * Undo the matches an import made with transactions typed by hand: each
     * loses the bank's text and id it took, unless they were changed since.
     * Returns how many went back.
     */
    private function unmatch(Import $import, string $batch): int
    {
        $count = 0;

        foreach ($import->rows()->where('status', RowStatus::MATCHED)->whereNotNull('transaction_id')->orderBy('line')->get() as $row) {
            $transaction = Transaction::query()->find($row->transaction_id);

            if ($transaction === null || $transaction->bank_text !== $row->bank_text) {
                continue;
            }

            $before = ['bank_text' => $transaction->bank_text, 'fitid' => $transaction->fitid];
            $transaction->bank_text = null;
            $transaction->fitid = null;
            $transaction->save();
            $count++;

            History::record(Action::TRANSACTION_UNMATCHED, 'transaction', $transaction->id, $before, [
                'bank_text' => null,
                'fitid' => null,
                'import_id' => $import->id,
                'import_line' => $row->line,
                'file_name' => $import->file_name,
            ], ['account_id' => $transaction->account_id, 'import_id' => $import->id, 'batch' => $batch]);
        }

        return $count;
    }

    // ---------------------------------------------------------------------
    // Preview

    /** OFX or QFX by its name, or by what it holds whatever it is called; otherwise CSV. */
    private function isOfx(string $bytes, string $fileName): bool
    {
        $start = substr($bytes, 0, 4096);

        return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), ['ofx', 'qfx'], true)
            || stripos($start, 'OFXHEADER') !== false
            || stripos($start, '<OFX') !== false;
    }

    private function previewOfx(ImportRequest $request, string $hash): ImportPreview
    {
        try {
            $file = (new OfxReader)->read($request->bytes);
        } catch (ImportFileException $e) {
            return new ImportPreview($request->fileName, $hash, strlen($request->bytes), 'ofx', null, null, null, [], [$e->getMessage()], []);
        }

        $format = $file->isQfx || str_ends_with(strtolower($request->fileName), '.qfx') ? 'qfx' : 'ofx';
        $statements = [];
        $problems = [];

        foreach ($file->statements as $statement) {
            $preview = $this->previewOfxStatement($statement, $request, count($file->statements));
            $statements[] = $preview;

            if ($preview->match === StatementPreview::UNMATCHED) {
                $problems[] = sprintf(
                    'Choose the account for the %s ending %s, add a new account from the file, or skip it.',
                    $statement->account->statementKind === OfxAccountRef::CARD ? 'card' : strtolower((string) ($statement->account->accountType ?? 'bank')).' account',
                    $statement->account->lastFour() ?? '(no number)',
                );
            }

            if ($preview->account !== null && $preview->account->exists && $preview->account->isArchived() && $preview->match !== StatementPreview::SKIPPED) {
                $problems[] = "{$preview->account->name} is archived. Restore it, choose another account, or skip this one.";
            }
        }

        $label = ($format === 'qfx' ? 'QFX (' : '').$file->versionLabel().($format === 'qfx' ? ')' : '');

        return new ImportPreview($request->fileName, $hash, strlen($request->bytes), $format, $file->version, $label, $file->institutionName, $statements, $problems, $file->notes, null, null, null, null, null, null, $file->encoding);
    }

    private function previewOfxStatement(OfxStatement $statement, ImportRequest $request, int $statementCount): StatementPreview
    {
        $ref = $statement->account;
        $choice = $request->accounts[$statement->position] ?? null;
        $suggestion = null;
        $reason = null;
        $account = null;

        if ($statement->error !== null) {
            $match = StatementPreview::SKIPPED;
        } elseif ($choice === 'skip') {
            $match = StatementPreview::SKIPPED;
        } elseif ($choice === 'new') {
            $match = StatementPreview::NEW;
            $account = $this->accountFromFile($statement, $request->newAccounts[$statement->position] ?? []);
        } elseif (is_int($choice) || (is_string($choice) && ctype_digit($choice))) {
            $match = StatementPreview::CHOSEN;
            $account = Account::query()->findOrFail((int) $choice);
        } elseif ($request->accountId !== null && $statementCount === 1) {
            $match = StatementPreview::CHOSEN;
            $account = Account::query()->findOrFail($request->accountId);
        } else {
            $remembered = AccountOfxId::query()->where('account_key', $ref->key())->first();

            if ($remembered !== null) {
                $match = StatementPreview::REMEMBERED;
                $account = $remembered->account;
            } else {
                $match = StatementPreview::UNMATCHED;
                [$suggestion, $reason] = $this->suggest($ref);
            }
        }

        if ($statement->error !== null || $match === StatementPreview::SKIPPED) {
            $why = $statement->error ?? 'You chose to skip this account.';
            $rows = array_map(static fn (StatementRow $row): PreviewRow => new PreviewRow($row, RowStatus::ACCOUNT_SKIPPED, $why), $statement->rows);

            return new StatementPreview($statement->position, StatementPreview::SKIPPED, null, $suggestion, $reason, $ref, $statement->startDate, $statement->endDate, $rows, null, null, null, $statement->ledgerBalance, $statement->ledgerDate, $statement->error, $statement->notes);
        }

        if ($account === null) {
            $rows = array_map(static fn (StatementRow $row): PreviewRow => new PreviewRow($row, $row->isReadable() ? RowStatus::ADDED : RowStatus::UNREADABLE, $row->problem), $statement->rows);

            return new StatementPreview($statement->position, $match, null, $suggestion, $reason, $ref, $statement->startDate, $statement->endDate, $rows, null, null, null, $statement->ledgerBalance, $statement->ledgerDate, null, $statement->notes);
        }

        $isNew = ! $account->exists;
        $rows = $this->duplicates->classify($account, $statement->rows, $request->keep, $isNew, $request->matches);

        return $this->statementPreview($statement->position, $match, $account, $ref, $statement->startDate, $statement->endDate, $rows, $statement->ledgerBalance, $statement->ledgerDate, $statement->notes, $isNew);
    }

    /**
     * @param  list<PreviewRow>  $rows
     * @param  list<string>  $notes
     */
    private function statementPreview(int $position, string $match, Account $account, ?OfxAccountRef $ref, ?string $start, ?string $end, array $rows, ?Money $ledger, ?string $ledgerDate, array $notes, bool $isNew): StatementPreview
    {
        $change = Money::sum(array_map(static fn (PreviewRow $r): Money => $r->row->amount, array_filter($rows, static fn (PreviewRow $r): bool => $r->adds())));
        $before = $isNew ? $account->openingBalance() : $this->balances->current($account);
        $check = null;

        if ($ledger !== null && $ledgerDate !== null) {
            $check = $this->ledgerCheck($account, $rows, $ledger, $ledgerDate, $isNew);
        }

        return new StatementPreview($position, $match, $account, null, null, $ref, $start, $end, $rows, $before, $before->plus($change), $check, $ledger, $ledgerDate, null, $notes);
    }

    /** @param list<PreviewRow> $rows */
    private function ledgerCheck(Account $account, array $rows, Money $bank, string $date, bool $isNew): LedgerCheck
    {
        $day = DateOnly::parse($date)->format('M j, Y');
        $onDay = $isNew
            ? ($date >= $account->opening_date->format('Y-m-d') ? $account->openingBalance() : null)
            : $this->balances->on($account, $date);

        if ($onDay === null) {
            return new LedgerCheck($bank, $date, null, null, sprintf(
                "The bank says %s on %s. Keep has no balance for %s before its opening date (%s), so the two can't be compared.",
                $bank->format(),
                $day,
                $account->name,
                $account->opening_date->format('M j, Y'),
            ));
        }

        $added = Money::sum(array_map(static fn (PreviewRow $r): Money => $r->row->amount, array_filter($rows, static fn (PreviewRow $r): bool => $r->adds() && $r->row->date <= $date)));
        $keep = $onDay->plus($added);

        if ($keep->equals($bank)) {
            return new LedgerCheck($bank, $date, $keep, true, sprintf("The bank says %s on %s. After this import, Keep's balance on that day is %s. They agree.", $bank->format(), $day, $keep->format()));
        }

        return new LedgerCheck($bank, $date, $keep, false, sprintf(
            "The bank says %s on %s. After this import, Keep's balance on that day is %s, %s apart. Nothing is changed to make them agree: look for a transaction missing from Keep, or one in it twice.",
            $bank->format(),
            $day,
            $keep->format(),
            $keep->minus($bank)->abs()->formatUnsigned(),
        ));
    }

    /**
     * An existing account to suggest for an OFX account Keep doesn't know
     * (KM11): one with the same last four digits, preferring the same bank
     * and the same kind (a card for a card statement).
     *
     * @return array{0: Account|null, 1: string|null}
     */
    private function suggest(OfxAccountRef $ref): array
    {
        $lastFour = $ref->lastFour();

        if ($lastFour === null) {
            return [null, null];
        }

        $candidates = Account::query()->active()->where('last_four', $lastFour)->orderBy('id')->get();
        $sameBank = static fn (Account $a): bool => $ref->institutionName !== null && $a->institution !== null && mb_strtolower(trim($a->institution)) === mb_strtolower(trim($ref->institutionName));
        $sameKind = static fn (Account $a): bool => ($ref->statementKind === OfxAccountRef::CARD) === ($a->kind === AccountKind::Credit);

        $best = $candidates->sortByDesc(static fn (Account $a): int => ($sameBank($a) ? 2 : 0) + ($sameKind($a) ? 1 : 0))->first();

        if ($best === null) {
            return [null, null];
        }

        $reason = $sameBank($best)
            ? "Suggested: {$best->name} is at {$best->institution} and also ends in {$lastFour}."
            : "Suggested: {$best->name} also ends in {$lastFour}.";

        return [$best, $reason];
    }

    /**
     * The account to add for an OFX account, unsaved: named after the bank
     * and the kind, opened the day before the file's first transaction with
     * the balance that makes Keep agree with the bank's own balance.
     *
     * @param  array{name?: string, kind?: string}  $details
     */
    private function accountFromFile(OfxStatement $statement, array $details): Account
    {
        $ref = $statement->account;
        $kind = isset($details['kind']) ? AccountKind::from($details['kind']) : match (true) {
            $ref->statementKind === OfxAccountRef::CARD => AccountKind::Credit,
            in_array(strtoupper((string) $ref->accountType), ['SAVINGS', 'MONEYMRKT', 'CD'], true) => AccountKind::Savings,
            strtoupper((string) $ref->accountType) === 'CREDITLINE' => AccountKind::Loan,
            default => AccountKind::Checking,
        };

        $dates = array_values(array_filter(array_map(static fn (StatementRow $r): ?string => $r->isReadable() ? $r->date : null, $statement->rows)));
        $first = $dates === [] ? ($statement->ledgerDate ?? Clock::date()) : min($dates);
        $openingDate = DateOnly::parse($first)->subDay()->format('Y-m-d');
        $opening = Money::zero();

        if ($statement->ledgerBalance !== null && $statement->ledgerDate !== null) {
            $through = array_filter($statement->rows, static fn (StatementRow $r): bool => $r->isReadable() && $r->repeatOf === null && $r->date <= $statement->ledgerDate);
            $opening = $statement->ledgerBalance->minus(Money::sum(array_map(static fn (StatementRow $r): Money => $r->amount, $through)));
        }

        $name = trim((string) ($details['name'] ?? ''));
        $name = $name !== '' ? $name : trim(sprintf('%s %s%s', $ref->institutionName ?? 'Bank', $kind->label(), $ref->lastFour() === null ? '' : ' '.$ref->lastFour()));

        return new Account([
            'name' => $name,
            'kind' => $kind,
            'opening_balance_minor' => $opening->minor(),
            'opening_date' => $openingDate,
            'institution' => $ref->institutionName,
            'last_four' => $ref->lastFour(),
        ]);
    }

    /**
     * A file from another app (Keep 0.3, W10): read with its preset (or as
     * QIF, or as Keep's own export) into one account. When the file names
     * several accounts, the rows of the one chosen are imported and the
     * others are left out, with a note.
     */
    private function previewApp(ImportRequest $request, string $hash, string $source): ImportPreview
    {
        $size = strlen($request->bytes);
        $format = $source === AppSource::QIF ? 'qif' : 'csv';

        try {
            $file = (new AppReader)->read($request->bytes, $source, $request->dayFirst);
        } catch (ImportFileException $e) {
            return new ImportPreview($request->fileName, $hash, $size, $format, null, null, null, [], [$e->getMessage()], []);
        }

        $account = $request->accountId === null ? null : Account::query()->find($request->accountId);

        if ($account === null) {
            return new ImportPreview($request->fileName, $hash, $size, $format, $file->version, $file->label, null, [], ['Choose the account the file goes into.'], $file->notes, null, null, null, null, $file->dateNote, null, null, $file);
        }

        $chosen = $request->fileAccount ?? ($file->accounts[0] ?? null);
        $mine = [];
        $others = [];

        foreach ($file->rows as $row) {
            if ((count($file->accounts) > 1 || $request->fileAccount !== null) && $row->app?->fileAccount !== null && $row->app->fileAccount !== $chosen) {
                $others[] = new PreviewRow($row, RowStatus::ACCOUNT_SKIPPED, 'From the file\'s account “'.$row->app->fileAccount.'”.');
            } else {
                $mine[] = $row;
            }
        }

        $rows = array_merge($this->duplicates->classify($account, $mine, $request->keep, false, $request->matches), $others);
        usort($rows, static fn (PreviewRow $a, PreviewRow $b): int => $a->line() <=> $b->line());
        $notes = $file->notes;

        if ($others !== []) {
            $notes[] = sprintf('%s from the file\'s other %s (%s) %s not imported here: import the file again for each, into its own account.', Show::count(count($others), 'row'), count($file->accounts) > 2 ? 'accounts' : 'account', implode(', ', array_values(array_diff($file->accounts, [$chosen]))), count($others) === 1 ? 'is' : 'are');
        }

        $problems = $account->isArchived() ? ["{$account->name} is archived. Restore it, or choose another account."] : [];
        $dates = array_values(array_filter(array_map(static fn (PreviewRow $r): ?string => $r->status === RowStatus::ACCOUNT_SKIPPED ? null : $r->row->date, $rows)));
        $statement = $this->statementPreview(1, StatementPreview::CSV, $account, null, $dates === [] ? null : min($dates), $dates === [] ? null : max($dates), $rows, null, null, [], false);

        return new ImportPreview($request->fileName, $hash, $size, $format, $file->version, $file->label, null, [$statement], $problems, $notes, null, null, null, null, $file->dateNote, null, null, $file);
    }

    private function previewCsv(ImportRequest $request, string $hash): ImportPreview
    {
        $size = strlen($request->bytes);
        $empty = static fn (array $problems, array $notes = []): ImportPreview => new ImportPreview($request->fileName, $hash, $size, 'csv', null, 'CSV', null, [], $problems, $notes);

        if ($request->accountId === null) {
            return $empty(['A CSV file does not say which account it is for. Choose the account.']);
        }

        $account = Account::query()->find($request->accountId);

        if ($account === null) {
            return $empty(['That account no longer exists. Choose another.']);
        }

        try {
            $file = (new CsvReader)->read($request->bytes);
        } catch (ImportFileException $e) {
            return $empty([$e->getMessage()]);
        }

        $notes = $file->notes;

        if ($file->preambleRows() > 0) {
            $notes[] = sprintf('Keep skipped %d %s above the column names (account details the bank prints first).', $file->preambleRows(), $file->preambleRows() === 1 ? 'row' : 'rows');
        }

        $names = $file->columnNames();
        $hasHeader = $file->headerRow() !== null;
        $saved = $account->csvMapping;
        $savedColumns = $saved === null ? null : CsvColumns::fromArray(json_decode($saved->mapping, true, 512, JSON_THROW_ON_ERROR));
        $fits = $savedColumns?->forColumns($names, $hasHeader);
        $dateReason = null;
        $amountReason = null;
        $columnsNote = null;
        $guessProblem = null;

        try {
            $guess = (new CsvGuesser)->guess($file, $account->kind, Currency::current()->code);
            $dateReason = $guess->dateReason;
            $amountReason = $guess->amountReason;
        } catch (KeepException $e) {
            $guess = null;
            $guessProblem = $e->getMessage();
        }

        if ($request->columns !== null) {
            $columns = $request->columns;
            $status = ImportPreview::COLUMNS_CHOSEN;
            $dateReason = $columns->dateFormat === $guess?->columns->dateFormat ? $dateReason : 'You chose '.$columns->dateFormat->value.'.';
        } elseif ($fits !== null) {
            $columns = $fits;
            $status = ImportPreview::COLUMNS_SAVED;
            $columnsNote = sprintf('Read with the columns saved for %s on %s.', $account->name, $saved->updated_at->format('M j, Y'));
            $dateReason = "Saved with the columns: {$columns->dateFormat->value}.";
        } else {
            $columns = $guess?->columns;
            $status = $savedColumns === null ? ImportPreview::COLUMNS_NEW : ImportPreview::COLUMNS_CHANGED;

            if ($savedColumns !== null) {
                $columnsNote = $this->columnsChangedNote($savedColumns, $names, $hasHeader, $account, $saved->updated_at->format('F j, Y'));
            }
        }

        if ($columns === null) {
            return new ImportPreview($request->fileName, $hash, $size, 'csv', null, 'CSV', null, [], [$guessProblem ?? 'Choose the columns.'], $notes, null, null, $status, $columnsNote, null, null, $file->encoding);
        }

        $problems = [];

        if ($account->isArchived()) {
            $problems[] = "{$account->name} is archived. Restore it, or choose another account.";
        }

        $rows = $this->duplicates->classify($account, CsvRows::read($file, $columns), $request->keep, false, $request->matches);
        $dates = array_values(array_filter(array_map(static fn (PreviewRow $r): ?string => $r->row->date, $rows)));
        $statement = $this->statementPreview(1, StatementPreview::CSV, $account, null, $dates === [] ? null : min($dates), $dates === [] ? null : max($dates), $rows, null, null, [], false);

        return new ImportPreview($request->fileName, $hash, $size, 'csv', null, 'CSV', null, [$statement], $problems, $notes, null, $columns, $status, $columnsNote, $dateReason, $amountReason, $file->encoding);
    }

    /** "This file has a column, Check Number, that the file you imported on October 3, 2026 didn't have..." (KM8). */
    private function columnsChangedNote(CsvColumns $saved, array $names, bool $hasHeader, Account $account, string $when): string
    {
        if (! $hasHeader || ! $saved->hasHeader) {
            return "The columns saved for {$account->name} on {$when} don't fit this file. Keep has guessed them again: check each one against the preview.";
        }

        $lower = static fn (array $list): array => array_map('mb_strtolower', $list);
        $added = array_values(array_filter($names, static fn (string $n): bool => ! in_array(mb_strtolower($n), $lower($saved->names), true)));
        $gone = array_values(array_filter($saved->names, static fn (string $n): bool => ! in_array(mb_strtolower($n), $lower($names), true)));
        $parts = [];

        if ($added !== []) {
            $parts[] = sprintf('This file has %s, %s, that the file you saved columns from on %s didn\'t have', count($added) === 1 ? 'a column' : 'columns', implode(', ', $added), $when);
        }

        if ($gone !== []) {
            $parts[] = sprintf('%s %s, %s', $added === [] ? 'This file is missing' : 'and it is missing', count($gone) === 1 ? 'a column' : 'columns', implode(', ', $gone));
        }

        return implode(' ', $parts).sprintf(', so the columns saved for %s don\'t fit it. Keep has guessed from the column names: check each one against the preview.', $account->name);
    }

    // ---------------------------------------------------------------------
    // Commit

    private function saveStatement(Import $import, StatementPreview $statement, ImportRequest $request): void
    {
        $account = $statement->account;

        if ($account !== null && ! $account->exists) {
            $account = $this->accounts->add($account->name, $account->kind, $account->openingBalance(), $account->opening_date, $account->institution, $account->last_four);
        }

        if ($statement->ofxAccount !== null && $account !== null
            && in_array($statement->match, [StatementPreview::CHOSEN, StatementPreview::NEW], true)
            && ($request->rememberIds[$statement->position] ?? true)) {
            $this->accounts->rememberOfxIds($account, $statement->ofxAccount);
        }

        $saved = ImportStatement::query()->create([
            'import_id' => $import->id,
            'position' => $statement->position,
            'account_id' => $account?->id,
            'matched_by' => $statement->match,
            'account_key' => $statement->ofxAccount?->key(),
            'institution_id' => $statement->ofxAccount?->institutionId,
            'last_four' => $statement->ofxAccount?->lastFour(),
            'statement_kind' => $statement->ofxAccount?->statementKind,
            'account_type' => $statement->ofxAccount?->accountType,
            'start_date' => $statement->startDate,
            'end_date' => $statement->endDate,
            'ledger_balance_minor' => $statement->ledgerBalance?->minor(),
            'ledger_date' => $statement->ledgerDate,
        ]);

        $used = [];

        foreach ($statement->rows as $preview) {
            $row = $preview->row;
            $transaction = null;

            if ($preview->adds() && $account !== null) {
                $fitid = $this->freeFitid($account, $row->fitid, $used);
                $used[] = $fitid;
                $transaction = $this->addTransaction($account, $import, $row->line, (string) $row->date, $row->amount, $row->bankText, $row->memo, $fitid, $row->app, $request->categoryMap);

                if ($preview->deletion !== null) {
                    $preview->deletion->delete();
                }
            } elseif ($preview->status === RowStatus::MATCHED && $preview->typed !== null && $account !== null) {
                $fitid = $this->freeFitid($account, $row->fitid, $used);
                $used[] = $fitid;
                $transaction = $this->match($preview->typed, $import, $row->line, $row->bankText, $fitid);
            }

            ImportRow::query()->create([
                'import_id' => $import->id,
                'import_statement_id' => $saved->id,
                'line' => $row->line,
                'status' => $preview->status,
                'account_id' => $account?->id,
                'date' => $row->date,
                'amount_minor' => $row->amount?->minor(),
                'bank_text' => $row->bankText,
                'memo' => $row->memo,
                'fitid' => $row->fitid,
                'raw' => $row->raw,
                'reason' => $preview->reason,
                'duplicate_of' => $preview->duplicateOf,
                'duplicate_transaction_id' => $preview->duplicate?->id,
                'duplicate_deletion_id' => $preview->status === RowStatus::DUPLICATE_SKIPPED ? $preview->deletion?->id : null,
                'duplicate_line' => $preview->duplicateLine,
                'transaction_id' => $transaction?->id,
            ]);
        }
    }

    /**
     * Match a row with a transaction typed by hand (W4): it keeps your payee,
     * category, memo and date, and takes the bank's text and id, so the next
     * download of the same row is already in Keep. It stays yours: undoing
     * the import takes the bank's text and id off again and leaves it.
     */
    private function match(Transaction $typed, Import $import, int $line, ?string $bankText, ?string $fitid): Transaction
    {
        $typed->refresh();
        $before = ['bank_text' => $typed->bank_text, 'fitid' => $typed->fitid];
        $typed->bank_text = $bankText;
        $typed->fitid = $fitid;
        $typed->save();

        History::record(Action::TRANSACTION_MATCHED, 'transaction', $typed->id, $before, [
            'bank_text' => $bankText,
            'fitid' => $fitid,
            'import_id' => $import->id,
            'import_line' => $line,
            'file_name' => $import->file_name,
        ], ['account_id' => $typed->account_id, 'import_id' => $import->id]);

        return $typed;
    }

    /**
     * @param  AppRow|null  $app  a row from another app's file: its payee and its category (mapped), or its split lines, are yours (W10)
     * @param  array<string, int|null>  $categoryMap  that app's category => the Keep category chosen
     */
    private function addTransaction(Account $account, Import $import, int $line, string $date, Money $amount, ?string $bankText, ?string $memo, ?string $fitid, ?AppRow $app = null, array $categoryMap = []): Transaction
    {
        $tidy = $bankText !== null && $this->settings->tidiesPayees() ? TidyNames::tidy($bankText) : '';
        $category = $app === null || $app->lines !== null || $app->transferTo !== null ? null : self::mapped($app->category, $categoryMap);

        $transaction = Transaction::query()->create([
            'account_id' => $account->id,
            'date' => $date,
            'amount_minor' => $amount->minor(),
            'payee' => TransactionService::payee($app?->payee ?? ($tidy !== '' ? $tidy : ($bankText ?? '(no description)'))),
            'payee_source' => $app?->payee !== null ? Transaction::BY_YOU : ($tidy !== '' ? Transaction::BY_TIDY : Transaction::BY_BANK),
            'category_id' => $category,
            'category_source' => $category === null ? null : Transaction::BY_YOU,
            'bank_text' => $bankText,
            'memo' => TransactionService::memo($memo),
            'source' => Transaction::IMPORTED,
            'import_id' => $import->id,
            'import_line' => $line,
            'fitid' => $fitid,
        ]);

        History::record(Action::TRANSACTION_IMPORTED, 'transaction', $transaction->id, null, TransactionService::described($transaction) + [
            'file_name' => $import->file_name,
        ], ['account_id' => $account->id, 'import_id' => $import->id]);

        // The rules: the payee and the category now, a transfer once every row is in.
        $decision = $this->rules->applyToNew($transaction);

        if ($decision->transfer !== null && $app?->transferTo === null) {
            $this->ruleTransfers[] = ['transaction' => $transaction, 'decision' => $decision];
        }

        // A split from another app's file comes in as one transaction with its lines (QIF's S lines, Keep's own export).
        if ($app?->lines !== null) {
            app(SplitService::class)->split($transaction->refresh(), array_map(static fn (array $l): SplitLine => new SplitLine(self::mapped($l['source'], $categoryMap), $l['amount'], $l['memo']), $app->lines));
        }

        // Keep 0.6 (Z4): its category's suggested tax tag, and the tags the rules add. A row that
        // becomes a transfer takes none (a split one's lines took their categories' tags above).
        if ($app?->lines === null && $decision->transfer === null && $app?->transferTo === null) {
            $tags = app(TagService::class);
            $tags->fromCategory($transaction->refresh());
            $tags->fromRules($transaction);
        }

        $this->added[$line] = $transaction;

        return $transaction;
    }

    /**
     * The transfers of this import (plan decision V7): those a rule asks for
     * (linked with the other side when it is in Keep, otherwise Keep adds it,
     * as when you mark one), then the suggested ones you ticked.
     */
    private function makeTransfers(ImportRequest $request): void
    {
        $transfers = app(TransferService::class);

        foreach ($this->ruleTransfers as ['transaction' => $transaction, 'decision' => $decision]) {
            $transaction->refresh();
            $rule = $decision->transfer;
            $other = Account::query()->find($rule->set_transfer_account_id);

            if ($other === null || $transaction->isTransfer()) {
                continue;
            }

            // What can't be a transfer is skipped, and the row stays imported as it is
            // (Keep 0.3, fix A.7); the review said why (ReviewNotes).
            $plan = $transfers->forRule($transaction->account_id, $transaction->date->format('Y-m-d'), $transaction->amount_minor, $other);

            if ($plan['problem'] !== null) {
                continue;
            }

            try {
                $plan['candidate'] !== null ? $transfers->link($transaction, $plan['candidate']) : $transfers->markWithNewSide($transaction, $other);
            } catch (KeepException) {
                continue;
            }

            $transaction->refresh();
            $transaction->transfer_rule_id = $rule->id;
            $transaction->save();

            History::record(Action::TRANSACTION_BY_RULE, 'transaction', $transaction->id, ['transfer_peer_id' => null], [
                'transfer_peer_id' => $transaction->transfer_peer_id,
                'other_account_id' => $other->id,
                'rules' => ['transfer' => $rule->name],
            ], ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id]);
        }

        foreach ($request->links as $line => $otherId) {
            $transaction = $this->added[(int) $line] ?? null;
            $other = Transaction::query()->find((int) $otherId);

            if ($transaction === null || $other === null) {
                continue;
            }

            $transaction->refresh();

            if (! $transaction->isTransfer() && ! $other->isTransfer() && ! $other->isSplit()) {
                try {
                    $transfers->link($transaction, $other);
                } catch (KeepException) {
                    continue;
                }
            }
        }
    }

    /**
     * The rows another app marks as transfers, ticked in the review (WM20):
     * linked with the other side when it is in Keep, otherwise Keep adds it,
     * as when you mark one. What can't be a transfer stays as it came.
     */
    private function makeAppTransfers(ImportRequest $request): void
    {
        $transfers = app(TransferService::class);

        foreach ($request->transfers as $line => $accountId) {
            $transaction = $this->added[(int) $line] ?? null;
            $other = Account::query()->find((int) $accountId);

            if ($transaction === null || $other === null) {
                continue;
            }

            $transaction->refresh();

            if ($transaction->isTransfer() || $transaction->isSplit() || $transaction->category_id !== null) {
                continue;
            }

            $plan = $transfers->forRule($transaction->account_id, $transaction->date->format('Y-m-d'), $transaction->amount_minor, $other);

            if ($plan['problem'] !== null) {
                continue;
            }

            try {
                $plan['candidate'] !== null ? $transfers->link($transaction, $plan['candidate']) : $transfers->markWithNewSide($transaction, $other);
            } catch (KeepException) {
                continue;
            }
        }
    }

    /**
     * The Keep category another app's category was matched with on the
     * categories step: one that exists and isn't retired, or none.
     *
     * @param  array<string, int|null>  $map
     */
    private static function mapped(?string $source, array $map): ?int
    {
        $id = $source === null ? null : ($map[$source] ?? null);

        if ($id === null) {
            return null;
        }

        $category = Category::query()->find($id);

        return $category === null || $category->isRetired() ? null : $category->id;
    }

    /**
     * The bank id to store: the row's own, or with "#2", "#3"... when that is
     * already taken in the account (a repeated row kept after all).
     *
     * @param  list<string|null>  $used
     */
    private function freeFitid(Account $account, ?string $fitid, array $used): ?string
    {
        if ($fitid === null) {
            return null;
        }

        $candidate = $fitid;

        // Compared whatever the letter case, as MySQL and MariaDB compare, so the unique key takes it on all three.
        $taken = array_map(DuplicateFinder::idKey(...), array_values(array_filter($used, static fn (?string $u): bool => $u !== null)));

        for ($n = 2; in_array(DuplicateFinder::idKey($candidate), $taken, true) || Transaction::query()->where('account_id', $account->id)->where(DB::raw('lower(fitid)'), DuplicateFinder::idKey($candidate))->exists(); $n++) {
            $candidate = "{$fitid}#{$n}";
        }

        return $candidate;
    }

    private function saveColumns(?Account $account, CsvColumns $columns): void
    {
        if ($account === null) {
            return;
        }

        $mapping = CsvMapping::query()->firstOrNew(['account_id' => $account->id]);
        $before = $mapping->exists ? json_decode($mapping->mapping, true, 512, JSON_THROW_ON_ERROR) : null;
        $after = $columns->toArray();

        $mapping->fill([
            'columns_key' => $columns->key(),
            'columns' => json_encode($columns->names, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'mapping' => json_encode($after, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $mapping->updated_at = Clock::utc();
        $mapping->save();

        if ($before !== $after) {
            History::record(Action::CSV_COLUMNS_SAVED, 'account', $account->id, $before, $after, ['account_id' => $account->id]);
        }
    }
}

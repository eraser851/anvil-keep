<?php

namespace App\Sample;

use Anvil\Core\Clock;
use App\Accounts\AccountKind;
use App\Attachments\AttachmentService;
use App\Budget\BudgetService;
use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Imports\RowStatus;
use App\Imports\StatementPreview;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BudgetAmount;
use App\Models\BudgetMove;
use App\Models\BudgetRollover;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\DebtPlan;
use App\Models\DebtPlanDebt;
use App\Models\DebtTerm;
use App\Models\Goal;
use App\Models\HistoryEntry;
use App\Models\Import;
use App\Models\ImportStatement;
use App\Models\PlannedItem;
use App\Models\Reconciliation;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\SampleRow;
use App\Models\TaxPayment;
use App\Models\Transaction;
use App\Money\Money;
use App\Payees\TidyNames;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Rules\RuleService;
use App\Rules\RuleSubject;
use App\Support\KeepException;
use App\Support\Month;
use App\Support\Saving;
use App\Taxes\PaymentService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Sample data (Keep 0.2, plan decision V11; mockup question VM17): the
 * Moreno household's twelve months, made up, with its budgets, rules and
 * recurring items, to look around before adding your own.
 *
 * - Offered on an install with no accounts. Loaded in one step, from
 *   resources/sample/moreno-household.json (the twelve-month test fixture's
 *   own rows), so every figure is the fixture's.
 * - Every row it adds is listed in sample_rows. While it is there, every
 *   page says "Sample data", and adding an account or importing asks to
 *   remove it first, so sample and real data never mix.
 * - Removing it deletes exactly what it added (and anything put in its
 *   accounts since), with their history. The starter categories, settings,
 *   sign-in and the household's name stay.
 */
final class SampleHousehold
{
    /** The October files of the 0.1 fixture, by their source name in HouseholdRows. */
    private const OCTOBER_FILES = [
        'lakeshore-sep-2026.qfx' => ['format' => 'qfx', 'accounts' => ['visa'], 'at' => '2026-09-26 18:48'],
        'csv-sep' => ['file' => 'northfield-checking-sep-2026.csv', 'format' => 'csv', 'accounts' => ['chk'], 'at' => '2026-10-03 20:15'],
        'mc-oct' => ['file' => 'pinecrest-activity-2026-10-23.csv', 'format' => 'csv', 'accounts' => ['mc'], 'at' => '2026-10-23 19:05'],
        'qfx-oct' => ['file' => 'lakeshore-oct-2026.qfx', 'format' => 'qfx', 'accounts' => ['visa', 'emg'], 'at' => '2026-10-24 09:30'],
        'csv-oct' => ['file' => 'northfield-checking-oct-2026.csv', 'format' => 'csv', 'accounts' => ['chk'], 'at' => '2026-10-24 09:41'],
    ];

    /** @var array<string, list<int>> table => ids added */
    private array $added = [];

    /** @var array<string, Account> */
    private array $accounts = [];

    /** @var array<string, Import> by file name */
    private array $imports = [];

    /** @var array<int, int> import id => the next row number */
    private array $lines = [];

    /** @var array<int, array<int, int>> import id => account id => its statement's id */
    private array $statements = [];

    /** @var list<array<string, mixed>> import_rows to add */
    private array $importRows = [];

    /** @var list<array<string, mixed>> history to add */
    private array $history = [];

    /** @var array<string, Category> by "Group › Name" */
    private array $categories = [];

    public function __construct(
        private readonly CategoryService $categoryService,
        private readonly BudgetService $budget,
        private readonly RuleService $rules,
        private readonly RecurringService $recurring,
        private readonly SplitService $splits,
    ) {}

    public function isLoaded(): bool
    {
        return SampleRow::query()->exists();
    }

    /** For the banner on every page: false when there are no tables yet (setup). */
    public function shows(): bool
    {
        try {
            return $this->isLoaded();
        } catch (QueryException) {
            return false;
        }
    }

    /** Sample data is offered on an install with no accounts. */
    public function canLoad(): bool
    {
        return ! $this->isLoaded() && ! Account::query()->exists();
    }

    /** @return array<string, mixed> resources/sample/moreno-household.json */
    public static function data(): array
    {
        return json_decode((string) file_get_contents(resource_path('sample/moreno-household.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Load the sample household, all or nothing. */
    public function load(): void
    {
        Saving::run(function (): void {
            if (! $this->canLoad()) {
                throw new KeepException('Sample data goes only into an install with no accounts, so it never mixes with yours.');
            }

            $data = self::data();
            $year = $data['year'];
            $october = $data['october'];
            $historyFrom = (int) HistoryEntry::query()->max('id');

            $this->categoryService->installStarterSet();
            $this->loadCategories();
            $this->loadAccounts($year, $october);
            $this->loadImports($year);
            $this->loadTransactions($year, $october);
            $this->flush();
            $this->loadSplits($year);
            $this->loadBudgets($year);
            $this->loadRules($year);
            $this->loadRecurring($year);
            $this->markWhatRulesSet();

            History::record(Action::SAMPLE_LOADED, 'sample', null, null, [
                'accounts' => count($this->added['accounts'] ?? []),
                'transactions' => count($this->added['transactions'] ?? []),
            ]);

            // Everything it wrote in the history goes with it.
            foreach (HistoryEntry::query()->where('id', '>', $historyFrom)->pluck('id') as $id) {
                $this->added['activity_history'][] = (int) $id;
            }

            $tags = [];

            foreach ($this->added as $table => $ids) {
                foreach (array_unique($ids) as $id) {
                    $tags[] = ['table_name' => $table, 'row_id' => $id];
                }
            }

            foreach (array_chunk($tags, 500) as $chunk) {
                SampleRow::query()->insert($chunk);
            }
        });
    }

    /**
     * What removing it deletes, counted from the sample itself.
     *
     * @return array{accounts: int, open: int, archived: int, transactions: int, imports: int, categories: list<string>, budget_months: int, moves: int, rules: int, recurring: int, attachments: int}
     */
    public function summary(): array
    {
        $accounts = Account::query()->whereIn('id', $this->ids('accounts'))->get();
        $months = BudgetAmount::query()->whereIn('id', $this->ids('budget_amounts'))->where('amount_minor', '>', 0)->pluck('month')->all();
        $first = $months === [] ? null : min($months);
        $latest = Transaction::query()->whereIn('account_id', $accounts->modelKeys())->max('date');

        return [
            'accounts' => $accounts->count(),
            'open' => $accounts->filter(fn (Account $a): bool => ! $a->isArchived())->count(),
            'archived' => $accounts->filter(fn (Account $a): bool => $a->isArchived())->count(),
            'transactions' => Transaction::query()->whereIn('account_id', $accounts->modelKeys())->count(),
            'imports' => count($this->ids('imports')),
            'categories' => Category::query()->with('group')->whereIn('id', $this->ids('categories'))->get()->map(fn (Category $c): string => $c->label().($c->isRetired() ? ', retired' : ''))->all(),
            'budget_months' => $first === null || $latest === null ? 0 : count(Month::range($first, Month::of((string) $latest))),
            'moves' => BudgetMove::query()->whereIn('id', $this->ids('budget_moves'))->whereNotNull('from_category_id')->count(),
            'rules' => count($this->ids('rules')),
            'recurring' => count($this->ids('recurring_items')),
            // Keep 0.4: files attached to its transactions since, which go with them.
            'attachments' => Attachment::query()->whereIn('transaction_id', Transaction::query()->whereIn('account_id', $accounts->modelKeys())->select('id'))->count(),
        ];
    }

    /** Remove the sample household: exactly what it added, and what was put in its accounts since. */
    public function remove(): void
    {
        Saving::run(function (): void {
            $accounts = $this->ids('accounts');
            $transactions = Transaction::query()->whereIn('account_id', $accounts)->pluck('id')->all();

            // Files attached to its transactions since (Keep 0.4): their rows go with the
            // transactions, their stored files once this is saved, unless another row uses them.
            app(AttachmentService::class)->forgetUnused(AttachmentService::hashesOf(array_map('intval', $transactions)));

            HistoryEntry::query()->whereIn('id', $this->ids('activity_history'))->delete();
            HistoryEntry::query()->whereIn('account_id', $accounts)->delete();

            foreach (array_chunk($transactions, 500) as $chunk) {
                HistoryEntry::query()->where('subject_type', 'transaction')->whereIn('subject_id', $chunk)->delete();
            }

            RecurringItem::query()->whereIn('id', $this->ids('recurring_items'))->delete();
            RecurringItem::query()->whereIn('account_id', $accounts)->delete();
            BudgetMove::query()->whereIn('id', $this->ids('budget_moves'))->delete();
            BudgetAmount::query()->whereIn('id', $this->ids('budget_amounts'))->delete();
            BudgetRollover::query()->whereIn('id', $this->ids('budget_rollovers'))->delete();

            // A payment recorded from one of its transactions (Keep 0.6) stays, unlinked, and its
            // history says so, as when that transaction is deleted by hand.
            foreach (array_chunk($transactions, 500) as $chunk) {
                foreach (Transaction::query()->whereIn('id', TaxPayment::query()->whereIn('transaction_id', $chunk)->select('transaction_id'))->get() as $paid) {
                    PaymentService::forgetTransaction($paid);
                }
            }

            foreach (array_chunk($transactions, 500) as $chunk) {
                Transaction::query()->whereIn('id', $chunk)->update(['transfer_peer_id' => null]);
            }

            foreach (array_chunk($transactions, 500) as $chunk) {
                Transaction::query()->whereIn('id', $chunk)->delete();
            }

            // Statements reconciled in its accounts since (Keep 0.3): they go with the accounts.
            Reconciliation::query()->whereIn('account_id', $accounts)->delete();
            // Goals whose money is in its accounts (Keep 0.4), with their entries; a goal recorded by hand stays.
            Goal::query()->whereIn('account_id', $accounts)->delete();
            // One-time expected items in or into its accounts (Keep 0.4).
            PlannedItem::query()->whereIn('account_id', $accounts)->orWhereIn('transfer_account_id', $accounts)->delete();
            // Debt plans with a debt in its accounts, kept or set aside, with their snapshots,
            // and those accounts' terms (Keep 0.4): a plan's debts hold their accounts.
            DebtPlan::query()->whereIn('id', DebtPlanDebt::query()->whereIn('account_id', $accounts)->select('debt_plan_id'))->delete();
            DebtTerm::query()->whereIn('account_id', $accounts)->delete();
            Rule::query()->whereIn('id', $this->ids('rules'))->delete();
            Rule::query()->whereIn('account_id', $accounts)->orWhereIn('set_transfer_account_id', $accounts)->delete();
            Import::query()->whereIn('id', $this->ids('imports'))->delete();
            Import::query()->whereIn('account_id', $accounts)->delete();
            Account::query()->whereIn('id', $accounts)->delete();
            Category::query()->whereIn('id', $this->ids('categories'))->delete();
            SampleRow::query()->delete();

            History::record(Action::SAMPLE_REMOVED, 'sample', null, null, ['accounts' => count($accounts), 'transactions' => count($transactions)]);
        });
    }

    // ---------------------------------------------------------------------

    /** @return list<int> */
    private function ids(string $table): array
    {
        return SampleRow::query()->where('table_name', $table)->pluck('row_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function tag(string $table, int $id): void
    {
        $this->added[$table][] = $id;
    }

    private function category(?string $label): ?Category
    {
        if ($label === null) {
            return null;
        }

        return $this->categories[$label] ?? throw new KeepException("The sample names a category Keep doesn't have: {$label}.");
    }

    private function loadCategories(): void
    {
        $fun = CategoryGroup::query()->where('name', 'Fun')->first();

        if ($fun !== null && ! Category::query()->where('category_group_id', $fun->id)->where('name', 'Video rentals')->exists()) {
            $video = Category::query()->create(['category_group_id' => $fun->id, 'name' => 'Video rentals', 'kind' => CategoryKind::Out, 'position' => 99, 'retired_at' => '2026-08-02 09:00:00']);
            $this->tag('categories', $video->id);
        }

        foreach (Category::query()->with('group')->get() as $category) {
            $this->categories[$category->label()] = $category;
        }
    }

    /**
     * @param  array<string, mixed>  $year
     * @param  array<string, mixed>  $october
     */
    private function loadAccounts(array $year, array $october): void
    {
        foreach ($october['accounts'] as $row) {
            $account = Account::query()->create([
                'name' => $row['name'],
                'kind' => AccountKind::from($row['kind']),
                'opening_balance_minor' => $year['opening'][$row['key']],
                'opening_date' => $year['opening_date'],
                'institution' => $row['institution'],
                'last_four' => $row['last_four'],
            ]);
            $this->accounts[$row['key']] = $account;
            $this->tag('accounts', $account->id);
        }

        foreach ($october['archived'] as $row) {
            $account = Account::query()->create([
                'name' => $row['name'],
                'kind' => AccountKind::from($row['kind']),
                'opening_balance_minor' => 0,
                'opening_date' => '2026-01-01',
                'institution' => $row['institution'],
                'last_four' => $row['last_four'],
                'archived_at' => $row['archived'].' 09:00:00',
            ]);
            $this->tag('accounts', $account->id);
        }
    }

    /** @param  array<string, mixed>  $year */
    private function loadImports(array $year): void
    {
        foreach ($year['files'] as $file) {
            $this->import($file['id'], $file['format'] === 'lakeshore-qfx' ? 'qfx' : 'csv', $file['accounts'], $file['imported_at'], $file['from'], $file['to']);
        }

        foreach (self::OCTOBER_FILES as $source => $file) {
            $this->import($file['file'] ?? $source, $file['format'], $file['accounts'], $file['at'], null, null, $source);
        }
    }

    /** @param  list<string>  $accounts */
    private function import(string $name, string $format, array $accounts, string $at, ?string $from, ?string $to, ?string $source = null): void
    {
        $import = Import::query()->create([
            'file_name' => $name,
            'file_hash' => hash('sha256', 'anvil-keep-sample:'.$name),
            'file_size' => 0,
            'format' => $format,
            'format_version' => $format === 'qfx' ? '102' : null,
            'institution' => $format === 'qfx' ? 'Lakeshore Bank' : null,
            'account_id' => $format === 'csv' ? $this->accounts[$accounts[0]]->id : null,
            'imported_at' => $at.':00',
            'user_id' => auth()->id(),
        ]);

        foreach ($accounts as $i => $key) {
            $statement = ImportStatement::query()->create([
                'import_id' => $import->id,
                'position' => $i + 1,
                'account_id' => $this->accounts[$key]->id,
                'matched_by' => $format === 'csv' ? StatementPreview::CSV : StatementPreview::REMEMBERED,
                'statement_kind' => $format === 'qfx' ? ($key === 'visa' ? 'card' : 'bank') : null,
                'start_date' => $from,
                'end_date' => $to,
            ]);
            $this->tag('import_statements', $statement->id);
            $this->statements[$import->id][$this->accounts[$key]->id] = $statement->id;
        }

        $this->imports[$source ?? $name] = $import;
        $this->lines[$import->id] = $format === 'csv' ? 2 : 1;
        $this->tag('imports', $import->id);
    }

    /**
     * @param  array<string, mixed>  $year
     * @param  array<string, mixed>  $october
     */
    private function loadTransactions(array $year, array $october): void
    {
        $rows = [];

        foreach ($year['rows'] as $row) {
            $rows[] = $row + ['file_memo' => null];
        }

        foreach ($year['from_files'] as $row) {
            $rows[] = $row + ['file_memo' => null];
        }

        foreach ($october['rows'] as $row) {
            $rows[] = ['source' => $row['source'] === 'manual' ? 'typed' : $row['source'], 'file_memo' => null] + $row;
        }

        usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        foreach ($rows as $row) {
            $this->transaction($row['account'], $row['date'], $row['amount'], $row['bank'] ?? null, $row['payee'], $row['category'], $row['memo'] ?? $row['file_memo'], $row['source']);
        }

        // Transfers: each side, linked; a side the bank didn't send is Keep's own "other side".
        foreach ($year['transfers'] as $t) {
            $out = $this->transaction($t['account'], $t['date'], $t['amount'], $t['bank'], $t['bank'], null, null, $t['source']);
            $in = $t['other_source'] === 'marked'
                ? $this->transaction($t['other'], $t['other_date'], -$t['amount'], null, $t['other_payee'], null, null, 'other_side')
                : $this->transaction($t['other'], $t['other_date'], -$t['amount'], $t['other_bank'], $t['other_bank'], null, null, $t['other_source']);
            $this->link($out, $in);
        }

        foreach ($october['transfers'] as $t) {
            $out = $this->transaction($t['from'], $t['date'], -$t['amount'], $t['from_bank'], $t['from_bank'], null, null, 'csv-oct');
            $in = $t['to_source'] === 'marked'
                ? $this->transaction($t['to'], $t['to_date'], $t['amount'], null, $t['to_payee'], null, null, 'other_side')
                : $this->transaction($t['to'], $t['to_date'], $t['amount'], $t['to_payee'], $t['to_payee'], null, null, $t['to_source']);
            $this->link($out, $in);
        }
    }

    private function transaction(string $account, string $date, int $amount, ?string $bank, string $payee, ?string $category, ?string $memo, string $source): Transaction
    {
        $import = $this->imports[$source] ?? null;
        $tidy = $bank === null ? '' : TidyNames::tidy($bank);
        $yours = $bank === null || $payee !== $bank;
        $category = $this->category($category);

        $transaction = Transaction::query()->create([
            'account_id' => $this->accounts[$account]->id,
            'date' => $date,
            'amount_minor' => $amount,
            'payee' => TransactionService::payee($yours ? $payee : ($tidy !== '' ? $tidy : $bank)),
            'payee_source' => $yours ? Transaction::BY_YOU : Transaction::BY_TIDY,
            'bank_text' => $bank,
            'memo' => TransactionService::memo($memo),
            'category_id' => $category?->id,
            'category_source' => $category === null ? null : Transaction::BY_YOU,
            'source' => $import !== null ? Transaction::IMPORTED : ($source === 'other_side' ? Transaction::OTHER_SIDE : Transaction::TYPED),
            'import_id' => $import?->id,
            'import_line' => $import === null ? null : $this->lines[$import->id],
        ]);
        $this->tag('transactions', $transaction->id);

        $described = TransactionService::described($transaction);
        $moment = $import?->imported_at?->format('Y-m-d H:i:s') ?? $date.' 21:00:00';

        if ($import !== null) {
            $this->importRows[] = [
                'import_id' => $import->id,
                'import_statement_id' => $this->statements[$import->id][$transaction->account_id] ?? null,
                'line' => $this->lines[$import->id]++,
                'status' => RowStatus::ADDED,
                'account_id' => $transaction->account_id,
                'date' => $date,
                'amount_minor' => $amount,
                'bank_text' => $bank,
                'memo' => $transaction->memo,
                'transaction_id' => $transaction->id,
            ];
        }

        $this->history[] = [
            'happened_at' => $moment,
            'user_id' => auth()->id(),
            'action' => $import !== null ? Action::TRANSACTION_IMPORTED : Action::TRANSACTION_ADDED,
            'subject_type' => 'transaction',
            'subject_id' => $transaction->id,
            'account_id' => $transaction->account_id,
            'import_id' => $import?->id,
            'old_values' => null,
            'new_values' => json_encode($described + ($import !== null ? ['file_name' => $import->file_name] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];

        return $transaction;
    }

    private function link(Transaction $a, Transaction $b): void
    {
        $a->transfer_peer_id = $b->id;
        $a->save();
        $b->transfer_peer_id = $a->id;
        $b->save();
    }

    /** The rows and history kept for one insert each, at the end. */
    private function flush(): void
    {
        $counts = [];

        foreach (array_chunk($this->importRows, 300) as $chunk) {
            DB::table('import_rows')->insert(array_map(static fn (array $r): array => $r + ['created_at' => Clock::utc(), 'updated_at' => Clock::utc()], $chunk));
        }

        foreach ($this->importRows as $row) {
            $counts[$row['import_id']] = ($counts[$row['import_id']] ?? 0) + 1;
        }

        foreach ($counts as $importId => $count) {
            Import::query()->whereKey($importId)->update(['row_count' => $count, 'added_count' => $count]);
        }

        foreach (DB::table('import_rows')->whereIn('import_id', array_keys($counts))->pluck('id') as $id) {
            $this->tag('import_rows', (int) $id);
        }

        foreach (array_chunk($this->history, 300) as $chunk) {
            HistoryEntry::query()->insert($chunk);
        }

        $this->importRows = [];
        $this->history = [];
    }

    /** @param  array<string, mixed>  $year */
    private function loadSplits(array $year): void
    {
        $find = fn (string $account, string $date, string $bank, int $amount): Transaction => Transaction::query()
            ->where('account_id', $this->accounts[$account]->id)->where('date', $date)->where('bank_text', $bank)->where('amount_minor', $amount)->firstOrFail();

        $lines = fn (array $split): array => array_map(fn (array $l): SplitLine => new SplitLine($this->category($l[0])?->id, Money::ofMinor($l[1]), $l[2] ?? null), $split);

        foreach ($year['rows'] as $row) {
            if (isset($row['split'])) {
                $this->splits->split($find($row['account'], $row['date'], $row['bank'], $row['amount']), $lines($row['split']));
            }
        }

        foreach ($year['october_splits'] as $s) {
            $this->splits->split($find($s['account'], $s['date'], $s['bank'], $s['amount']), $lines($s['split']));
        }

        foreach (DB::table('transaction_splits')->whereIn('transaction_id', $this->added['transactions'])->pluck('id') as $id) {
            $this->tag('transaction_splits', (int) $id);
        }
    }

    /** @param  array<string, mixed>  $year */
    private function loadBudgets(array $year): void
    {
        $amountsFrom = (int) BudgetAmount::query()->max('id');
        $rolloversFrom = (int) BudgetRollover::query()->max('id');
        $byId = fn (array $amounts): array => array_combine(
            array_map(fn (string $label): int => $this->category($label)->id, array_keys($amounts)),
            array_map(static fn (int $cents): Money => Money::ofMinor($cents), array_values($amounts)),
        );

        foreach ($year['budget']['set'] as $month => $amounts) {
            $this->budget->setAmounts($month, $byId($amounts));
        }

        foreach ($year['budget']['expected_in'] as $month => $amounts) {
            $this->budget->setAmounts($month, $byId($amounts));
        }

        foreach ($year['budget']['rollover'] as $label) {
            $this->budget->setRollover($this->category($label), true);
        }

        foreach ($year['envelope']['extra'] as $month => $amounts) {
            foreach ($amounts as $label => $cents) {
                $this->tag('budget_moves', $this->budget->move($month.'-01', null, $this->category($label), Money::ofMinor($cents))->id);
            }
        }

        foreach ($year['envelope']['moves'] as $move) {
            $this->tag('budget_moves', $this->budget->move($move['date'], $this->category($move['from']), $this->category($move['to']), Money::ofMinor($move['amount']), $move['memo'] ?? null)->id);
        }

        foreach (BudgetAmount::query()->where('id', '>', $amountsFrom)->pluck('id') as $id) {
            $this->tag('budget_amounts', (int) $id);
        }

        foreach (BudgetRollover::query()->where('id', '>', $rolloversFrom)->pluck('id') as $id) {
            $this->tag('budget_rollovers', (int) $id);
        }
    }

    /** @param  array<string, mixed>  $year */
    private function loadRules(array $year): void
    {
        $ops = ['starts with' => Rule::STARTS_WITH, 'contains' => Rule::CONTAINS, 'is' => Rule::IS];

        foreach ($year['rules'] as $r) {
            $rule = $this->rules->add([
                'name' => $r['name'],
                'match_field' => $r['when']['field'] === 'bank' ? Rule::BANK : Rule::PAYEE,
                'match_op' => $ops[$r['when']['op']],
                'match_text' => $r['when']['text'],
                'account_id' => isset($r['when']['account']) ? $this->accounts[$r['when']['account']]->id : null,
                'direction' => $r['when']['direction'] ?? null,
                'amount_max' => isset($r['when']['amount_max']) ? Money::ofMinor($r['when']['amount_max']) : null,
                'set_payee' => $r['set']['payee'] ?? null,
                'set_category_id' => isset($r['set']['category']) ? $this->category($r['set']['category'])->id : null,
                'set_transfer_account_id' => isset($r['set']['transfer']) ? $this->accounts[$r['set']['transfer']]->id : null,
                'enabled' => $r['on'],
            ]);
            $this->tag('rules', $rule->id);
        }
    }

    /** @param  array<string, mixed>  $year */
    private function loadRecurring(array $year): void
    {
        foreach ($year['recurring'] as $r) {
            $item = $this->recurring->add([
                'name' => $r['name'],
                'kind' => $r['kind'],
                'payee' => $r['payee'],
                'account_id' => $this->accounts[$r['account']]->id,
                'category_id' => $this->category($r['category'])?->id,
                'transfer_account_id' => isset($r['transfer_to']) ? $this->accounts[$r['transfer_to']]->id : null,
                'rhythm' => Rhythm::from($r['rhythm']),
                'amount' => Money::ofMinor($r['amount']),
                'about' => $r['about'],
                'next_date' => $r['next'] ?? $r['cancelled'],
            ]);

            if ($r['added'] === 'confirmed') {
                $item->added = RecurringItem::CONFIRMED;
                $item->save();
            }

            if ($r['status'] === RecurringItem::CANCELLED) {
                $this->recurring->cancel($item, $r['cancelled']);
            }

            if ($r['review'] ?? false) {
                $this->recurring->setReview($item, true);
            }

            $this->tag('recurring_items', $item->id);
        }
    }

    /**
     * The sample's rules, as if they had set what they match: where a rule's
     * payee or category is what the transaction has, it is marked as set by
     * that rule, so the Rules page shows what each one does.
     */
    private function markWhatRulesSet(): void
    {
        $rules = $this->rules->all();

        foreach (Transaction::query()->whereIn('id', $this->added['transactions'])->whereNotNull('bank_text')->get() as $transaction) {
            $decision = $this->rules->decide(RuleSubject::of($transaction), $rules);
            $changes = [];

            if ($decision->payee !== null && $transaction->payee === $decision->payee->set_payee) {
                $changes += ['payee_source' => Transaction::BY_RULE, 'payee_rule_id' => $decision->payee->id];
            }

            if ($decision->category !== null && $transaction->category_id === $decision->category->set_category_id) {
                $changes += ['category_source' => Transaction::BY_RULE, 'category_rule_id' => $decision->category->id];
            }

            if ($decision->transfer !== null && $transaction->isTransfer() && Transaction::query()->whereKey($transaction->transfer_peer_id)->value('account_id') === $decision->transfer->set_transfer_account_id) {
                $changes['transfer_rule_id'] = $decision->transfer->id;
            }

            if ($changes !== []) {
                Transaction::query()->whereKey($transaction->id)->update($changes);
            }
        }
    }
}

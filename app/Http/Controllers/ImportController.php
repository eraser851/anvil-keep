<?php

namespace App\Http\Controllers;

use App\Accounts\AccountKind;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\History\History;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Imports\Apps\AppSource;
use App\Imports\Apps\CategoryMatch;
use App\Imports\Csv\CsvColumns;
use App\Imports\Csv\CsvFile;
use App\Imports\Csv\CsvReader;
use App\Imports\Csv\DateFormat;
use App\Imports\ImportHistory;
use App\Imports\ImportPreview;
use App\Imports\ImportService;
use App\Imports\PendingImport;
use App\Imports\PendingImports;
use App\Imports\ReviewNotes;
use App\Imports\RowStatus;
use App\Imports\StatementPreview;
use App\Models\Account;
use App\Models\AccountOfxId;
use App\Models\Category;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Models\User;
use App\Payees\UntidyPayees;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Show;
use App\Transactions\TransactionService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Importing a statement you downloaded (plan item 7, plan decision K6), in
 * steps: choose a file and an account; for an OFX or QFX file, match its
 * accounts (KM11); for a CSV file, match the columns, with a preview, when no
 * saved columns fit it (KM7, KM8); review, with possible duplicates shown for
 * you to keep or skip and never dropped silently (KM9, KM10); then the result,
 * where a skipped row can be kept after all, and undo of the whole import at
 * any time (KM13). Nothing is imported before the review's button.
 *
 * Every step reads the file again through ImportService::preview(), with the
 * choices made so far; the file waits in the data folder (PendingImports).
 */
class ImportController extends Controller
{
    use RefusesPlainly;

    /** The biggest statement file taken, in kilobytes. */
    private const MAX_KB = 5120;

    public function __construct(
        private readonly ImportService $imports,
        private readonly PendingImports $pending,
        private readonly ImportHistory $history,
    ) {}

    // ---------------------------------------------------------------------
    // The imports history

    public function index(HouseholdSettings $settings, UntidyPayees $untidy): View
    {
        $imports = Import::query()->statementFiles()->orderByDesc('imported_at')->orderByDesc('id')->get();
        $perStatement = ImportRow::query()
            ->whereIn('status', [RowStatus::ADDED, RowStatus::DUPLICATE_KEPT])
            ->whereNotNull('import_statement_id')
            ->groupBy('import_id', 'import_statement_id')
            ->select('import_id', 'import_statement_id', DB::raw('count(*) as total'))
            ->orderBy('import_statement_id')
            ->get()
            ->groupBy('import_id');

        return view('imports.index', [
            'imports' => $imports,
            // Keep 0.5: investment activity files are listed, and undone, under Plan › Investments › Activity.
            'activityFiles' => Import::query()->activityFiles()->count(),
            'history' => $this->history,
            'perStatement' => $perStatement,
            'tidy' => $settings->tidiesPayees(),
            'untidy' => $untidy->all()->count(),
        ]);
    }

    // ---------------------------------------------------------------------
    // 1. Choose a file

    public function create(Request $request): View
    {
        return view('imports.create', [
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'selected' => old('account', $request->query('account', 'auto')),
            'recent' => Import::query()->statementFiles()->whereNull('undone_at')->orderByDesc('imported_at')->orderByDesc('id')->limit(3)->get(),
            'history' => $this->history,
            'maxKb' => self::MAX_KB,
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_KB],
            'account' => ['nullable', 'string'],
            'source' => ['nullable', Rule::in(AppSource::CHOICES)],
        ], [
            'file.required' => 'Choose the statement file you downloaded.',
            'file.uploaded' => 'The file did not arrive. Try choosing it again.',
            'file.max' => 'The file is bigger than '.(self::MAX_KB / 1024).' MB. A bank statement is usually much smaller: check that this is the right file.',
        ]);

        $choice = (string) ($data['account'] ?? 'auto');
        $accountId = ctype_digit($choice) ? (int) $choice : null;

        if ($accountId !== null && ! Account::query()->active()->whereKey($accountId)->exists()) {
            return back()->withInput()->withErrors(['account' => 'Choose one of your accounts, or let the file say.']);
        }

        $file = $request->file('file');
        $bytes = (string) $file->get();

        if ($bytes === '') {
            return back()->withInput()->withErrors(['file' => 'The file is empty.']);
        }

        $pending = $this->pending->put((string) $file->getClientOriginalName(), $bytes, $accountId, self::userId());
        $pending = $this->pending->find($pending, self::userId());
        $source = (string) ($data['source'] ?? AppSource::BANK);

        if ($source !== AppSource::BANK) {
            $pending = $this->pending->choose($pending, ['source' => $source]);
        }

        $preview = $this->imports->preview(PendingImports::request($pending));

        // A file from another app (Keep 0.3, W10): its categories are matched next, with the account.
        if ($preview->isFromApp() || ($source !== AppSource::BANK && $preview->statements === [])) {
            if (! $preview->isFromApp()) {
                $this->pending->forget($pending);

                return back()->withInput()->withErrors(['file' => implode(' ', $preview->problems)]);
            }

            return redirect()->route('imports.pending.categories', $pending->token);
        }

        if ($preview->format === 'csv' && $accountId === null) {
            $this->pending->forget($pending);

            return back()->withInput()->withErrors(['account' => 'A CSV file does not say which account it is for. Choose the account.']);
        }

        if ($preview->statements === [] && $preview->columns === null && $preview->columnsStatus === null) {
            $this->pending->forget($pending);

            return back()->withInput()->withErrors(['file' => implode(' ', $preview->problems)]);
        }

        return redirect()->to($this->nextStep($pending, $preview));
    }

    // ---------------------------------------------------------------------
    // 2a. An OFX or QFX file: match its accounts

    public function accounts(string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $preview = $this->imports->preview(PendingImports::request($pending));

        if ($preview->isFromApp()) {
            return redirect()->route('imports.pending.categories', $token);
        }

        if ($preview->format === 'csv') {
            return redirect()->route('imports.pending.columns', $token);
        }

        $remembered = AccountOfxId::query()
            ->whereIn('account_key', array_filter(array_map(static fn (StatementPreview $s): ?string => $s->ofxAccount?->key(), $preview->statements)))
            ->pluck('remembered_at', 'account_key');

        return view('imports.accounts', [
            'pending' => $pending,
            'preview' => $preview,
            'accounts' => Account::query()->orderBy('name')->get(),
            'kinds' => AccountKind::cases(),
            'remembered' => $remembered,
        ]);
    }

    public function saveAccounts(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $preview = $this->imports->preview(PendingImports::request($pending));
        $accounts = [];
        $remember = [];
        $new = [];

        foreach ($preview->statements as $statement) {
            $position = $statement->position;
            $choice = (string) $request->input("account.{$position}", '');

            if ($choice === 'new') {
                $kind = (string) $request->input("new_kind.{$position}", '');
                $new[$position] = array_filter([
                    'name' => trim((string) $request->input("new_name.{$position}", '')),
                    'kind' => AccountKind::tryFrom($kind)?->value,
                ]);
            }

            if ($choice === 'new' || $choice === 'skip' || (ctype_digit($choice) && Account::query()->whereKey((int) $choice)->exists())) {
                $accounts[$position] = ctype_digit($choice) ? (int) $choice : $choice;
            }

            $remember[$position] = $request->boolean("remember.{$position}");
        }

        $pending = $this->pending->choose($pending, ['accounts' => $accounts, 'remember_ids' => $remember, 'new_accounts' => $new, 'account_id' => null]);
        $preview = $this->imports->preview(PendingImports::request($pending));

        if (! $preview->canImport()) {
            return redirect()->route('imports.pending.accounts', $token)->withErrors(['form' => implode(' ', $preview->problems)]);
        }

        return redirect()->route('imports.pending.review', $token);
    }

    // ---------------------------------------------------------------------
    // 2b. A CSV file: match the columns

    public function columns(string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $preview = $this->imports->preview(PendingImports::request($pending));

        if ($preview->isFromApp()) {
            return redirect()->route('imports.pending.categories', $token);
        }

        if ($preview->format !== 'csv') {
            return redirect()->route('imports.pending.accounts', $token);
        }

        $file = self::csv($pending);
        $statement = $preview->statements[0] ?? null;

        return view('imports.columns', [
            'pending' => $pending,
            'preview' => $preview,
            'statement' => $statement,
            'account' => Account::query()->find($pending->choices['account_id'] ?? 0),
            'columns' => $preview->columns,
            'names' => $file?->columnNames() ?? [],
            'hasHeader' => $file?->headerRow() !== null,
            'lines' => $file === null ? 0 : count($file->nonBlank()),
            'formats' => DateFormat::cases(),
            'rawRows' => $file === null ? [] : array_slice($file->dataRows(), 0, 5, true),
            'readRows' => $statement === null ? [] : array_slice($statement->rows, 0, 5),
        ]);
    }

    public function saveColumns(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $file = self::csv($pending);
        $names = $file?->columnNames() ?? [];

        $data = $request->validate([
            'amounts' => ['required', Rule::in([CsvColumns::TWO, CsvColumns::MINUS_OUT, CsvColumns::MINUS_IN])],
            'date' => ['required', 'string', Rule::in($names)],
            'format' => ['required', Rule::enum(DateFormat::class)],
            'payee' => ['required', 'string', Rule::in($names)],
            'memo' => ['nullable', 'string', Rule::in($names)],
            'amount' => ['nullable', 'string', Rule::in($names)],
            'out' => ['nullable', 'string', Rule::in($names)],
            'in' => ['nullable', 'string', Rule::in($names)],
        ], [
            '*.in' => 'Choose one of the file\'s columns.',
            'amounts.required' => 'Choose how the file shows amounts.',
        ]);

        try {
            $two = $data['amounts'] === CsvColumns::TWO;
            $guessed = $this->imports->preview(PendingImports::request($pending))->columns;
            $columns = new CsvColumns(
                $names,
                $file?->headerRow() !== null,
                $data['date'],
                DateFormat::from($data['format']),
                $data['payee'],
                ($data['memo'] ?? '') === '' ? null : $data['memo'],
                $data['amounts'],
                $two ? null : ($data['amount'] ?? $data['out'] ?? null),
                $two ? ($data['out'] ?? $data['amount'] ?? null) : null,
                $two ? ($data['in'] ?? null) : null,
                $guessed?->decimalMark ?? '.',
            );
        } catch (KeepException $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        $this->pending->choose($pending, ['columns' => $columns->toArray(), 'remember_columns' => $request->boolean('remember')]);

        // "Update the preview" shows the columns step again with the new choices.
        if ($request->input('then') === 'preview') {
            return redirect()->route('imports.pending.columns', $token);
        }

        return redirect()->route('imports.pending.review', $token);
    }

    // ---------------------------------------------------------------------
    // 3. Review

    public function review(Request $request, string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $preview = $this->imports->preview(PendingImports::request($pending));

        if (! $preview->canImport()) {
            $step = $preview->isFromApp() ? 'imports.pending.categories' : ($preview->format === 'csv' ? 'imports.pending.columns' : 'imports.pending.accounts');

            return redirect()->route($step, $token)->withErrors(['form' => implode(' ', $preview->problems)]);
        }

        // The transactions the possible duplicates match, with where each came from.
        (new EloquentCollection(collect($preview->statements)->flatMap(fn (StatementPreview $s) => $s->rows)->map(fn ($row) => $row->duplicate)->filter()->values()->all()))
            ->load(['import', 'account']);

        $notes = app(ReviewNotes::class)->for($preview);
        $app = $this->appReview($preview, $pending);

        return view('imports.review', [
            'pending' => $pending,
            'preview' => $preview,
            'columnsChosen' => isset($pending->choices['columns']),
            'notes' => $notes,
            'ruleCounts' => ReviewNotes::counts($notes),
            'pickers' => $this->pickers($preview, $notes, $app['appCategories']),
            'choosable' => app(CategoryService::class)->choosable(),
            'onlyNeeds' => $request->boolean('needs'),
            // Keep 0.6: the Tax tag column, when there are tags, and the categories that suggest one.
            'showTaxTags' => TaxTag::query()->whereNull('retired_at')->exists(),
            'taxCategories' => Category::query()->with(['group', 'suggestedTag'])->whereNotNull('suggested_tax_tag_id')->get()->keyBy('id'),
        ] + $app);
    }

    /**
     * The category picker of each new row (Keep 0.3, W11; WM16), by row: the
     * category it starts at (what a rule or another app's category sets, or
     * none: "Needs a category"). A row that becomes a transfer or a split has
     * no picker.
     *
     * @param  array<int, array<string, mixed>>  $notes
     * @param  array<int, Category|null>  $appCategories
     * @return array<int, int|null>
     */
    private function pickers(ImportPreview $preview, array $notes, array $appCategories): array
    {
        $pickers = [];

        foreach ($preview->statements as $statement) {
            foreach ($statement->rowsWith(RowStatus::ADDED) as $row) {
                $app = $row->row->app;
                $note = $notes[$row->line()] ?? [];

                if (($app !== null && ($app->transferTo !== null || $app->lines !== null))
                    || (($note['transfer'] ?? null) !== null && ($note['transfer_problem'] ?? null) === null)) {
                    continue;
                }

                $pickers[$row->line()] = ($appCategories[$row->line()] ?? null)?->id ?? ($note['category'] ?? null)?->id;
            }
        }

        return $pickers;
    }

    // ---------------------------------------------------------------------
    // 2c. A file from another app: match its categories (Keep 0.3, W10)

    public function categories(string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $request = PendingImports::request($pending);
        $preview = $this->imports->preview($request);

        if (! $preview->isFromApp()) {
            return redirect()->route($preview->format === 'csv' ? 'imports.pending.columns' : 'imports.pending.accounts', $token);
        }

        $file = $preview->app;
        $choosable = app(CategoryService::class)->choosable();
        $saved = (array) ($pending->choices['category_map'] ?? []);
        $rows = [];

        foreach ($file->categories() as $source) {
            $suggested = CategoryMatch::suggest($source, $choosable);
            $rows[] = [
                'source' => $source,
                'suggested' => $suggested,
                'selected' => array_key_exists($source, $saved) ? $saved[$source] : $suggested?->id,
            ];
        }

        return view('imports.categories', [
            'pending' => $pending,
            'preview' => $preview,
            'file' => $file,
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'accountId' => $request->accountId,
            'fileAccount' => $request->fileAccount ?? ($file->accounts[0] ?? null),
            'dayFirst' => $request->dayFirst,
            'categories' => $choosable,
            'rows' => $rows,
        ]);
    }

    public function saveCategories(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $preview = $this->imports->preview(PendingImports::request($pending));

        if (! $preview->isFromApp()) {
            return redirect()->route('imports.pending.review', $token);
        }

        $data = $request->validate([
            // "Read the dates again" may come before an account is chosen.
            'account' => [Rule::requiredIf($request->input('then') !== 'dates'), 'nullable', 'integer', Rule::exists('accounts', 'id')],
            'file_account' => ['nullable', 'string', Rule::in($preview->app->accounts)],
            'day_first' => ['nullable', 'boolean'],
        ], [
            'account.required' => 'Choose the account the file goes into.',
            'account.exists' => 'Choose one of your accounts.',
        ]);

        $map = [];
        $given = (array) $request->input('map', []);

        // The form names each of the file's categories by its place in the list.
        foreach ($preview->app->categories() as $i => $source) {
            $choice = $given[$i] ?? '';
            $map[$source] = is_scalar($choice) && ctype_digit((string) $choice) && Category::query()->whereKey((int) $choice)->whereNull('retired_at')->exists() ? (int) $choice : null;
        }

        $this->pending->choose($pending, [
            'account_id' => isset($data['account']) ? (int) $data['account'] : null,
            'file_account' => $data['file_account'] ?? null,
            'day_first' => (bool) ($data['day_first'] ?? false),
            'category_map' => $map,
        ]);

        if ($request->input('then') === 'dates') {
            return redirect()->route('imports.pending.categories', $token);
        }

        return redirect()->route('imports.pending.review', $token);
    }

    /**
     * What the review shows for another app's rows: each row's category as
     * matched, and the transfer it offers when one of your accounts has the
     * name the file gives (WM20).
     *
     * @return array{appCategories: array<int, Category|null>, appTransfers: array<int, Account>}
     */
    private function appReview(ImportPreview $preview, PendingImport $pending): array
    {
        if (! $preview->isFromApp()) {
            return ['appCategories' => [], 'appTransfers' => []];
        }

        $map = (array) ($pending->choices['category_map'] ?? []);
        $categories = Category::query()->with('group')->whereKey(array_filter($map))->get()->keyBy('id');
        $accounts = Account::query()->active()->get();
        $own = $preview->statements[0]->account?->id;
        $byRow = [];
        $transfers = [];

        foreach ($preview->statements[0]->rows ?? [] as $row) {
            $app = $row->row->app;

            if ($app === null) {
                continue;
            }

            if ($app->transferTo !== null) {
                $match = $accounts->first(fn (Account $a): bool => $a->id !== $own && mb_strtolower(trim($a->name)) === mb_strtolower(trim($app->transferTo)));

                if ($match !== null) {
                    $transfers[$row->line()] = $match;
                }

                continue;
            }

            $id = $app->category === null ? null : ($map[$app->category] ?? null);
            $byRow[$row->line()] = $id === null ? null : ($categories[$id] ?? null);
        }

        return ['appCategories' => $byRow, 'appTransfers' => $transfers];
    }

    public function commit(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $keep = [];

        foreach ((array) $request->input('duplicate', []) as $line => $choice) {
            if ($choice === 'keep' && ctype_digit((string) $line)) {
                $keep[] = (int) $line;
            }
        }

        // Suggested transfers you ticked (V7): by row, the transaction to link with.
        $links = [];

        foreach ((array) $request->input('link', []) as $line => $transactionId) {
            if (ctype_digit((string) $line) && ctype_digit((string) $transactionId)) {
                $links[(int) $line] = (int) $transactionId;
            }
        }

        // "Looks like one you typed" ticked (Keep 0.3, W4): by row, the transaction typed by hand.
        $matches = [];

        foreach ((array) $request->input('match', []) as $line => $transactionId) {
            if (ctype_digit((string) $line) && ctype_digit((string) $transactionId)) {
                $matches[(int) $line] = (int) $transactionId;
            }
        }

        // A row another app marks as a transfer, ticked (Keep 0.3, WM20): by row, the account.
        $transfers = [];

        foreach ((array) $request->input('transfer', []) as $line => $accountId) {
            if (ctype_digit((string) $line) && ctype_digit((string) $accountId)) {
                $transfers[(int) $line] = (int) $accountId;
            }
        }

        // A category chosen on a row in the review (Keep 0.3, W11): "" is "Needs a category".
        $chosen = [];
        $choosable = app(CategoryService::class)->choosable()->keyBy('id');

        foreach ((array) $request->input('category', []) as $line => $categoryId) {
            if (! ctype_digit((string) $line)) {
                continue;
            }

            if ($categoryId === '' || $categoryId === null) {
                $chosen[(int) $line] = null;
            } elseif (is_scalar($categoryId) && ctype_digit((string) $categoryId) && $choosable->has((int) $categoryId)) {
                $chosen[(int) $line] = (int) $categoryId;
            } else {
                return redirect()->route('imports.pending.review', $token)->withInput()
                    ->withErrors(['form' => "One of the categories chosen can't be used any more. Choose it again, then import."]);
            }
        }

        try {
            $import = $this->imports->commit(PendingImports::request($pending, $keep, $links, $matches, $transfers));
            $this->applyChosenCategories($import, $chosen);
        } catch (KeepException $e) {
            // A second submit of the same review (Keep 0.3): the first one imported it.
            $done = Import::query()->where('pending_token', $token)->first();

            if ($done !== null) {
                $this->pending->forget($pending);

                return redirect()->route('imports.show', $done)->with('status', $e->getMessage());
            }

            return redirect()->route('imports.pending.review', $token)->withErrors(['form' => $e->getMessage()]);
        }

        $this->pending->forget($pending);
        app(RecurringService::class)->refreshAll(DateOnly::today());

        return redirect()->route('imports.show', $import)->with('imported', true);
    }

    /**
     * Give the imported rows the categories chosen in the review, as yours,
     * where one differs from what the import set. A row that became a
     * transfer or a split, or wasn't imported, is left as it is.
     *
     * @param  array<int, int|null>  $chosen  by row
     */
    private function applyChosenCategories(Import $import, array $chosen): void
    {
        if ($chosen === []) {
            return;
        }

        $rows = ImportRow::query()->where('import_id', $import->id)->whereIn('line', array_keys($chosen))->whereNotNull('transaction_id')->pluck('transaction_id', 'line');
        $batch = History::batch();

        foreach (Transaction::query()->withExists('splits')->whereKey($rows->values()->all())->get() as $transaction) {
            $line = (int) $rows->search($transaction->id);
            $categoryId = $chosen[$line] ?? null;

            if ($transaction->isTransfer() || $transaction->splits_exists || $transaction->category_id === $categoryId) {
                continue;
            }

            app(TransactionService::class)->edit($transaction, ['category_id' => $categoryId], $batch);
        }
    }

    public function cancel(string $token): RedirectResponse
    {
        $pending = $this->pending->find($token, self::userId());

        if ($pending !== null) {
            $this->pending->forget($pending);
        }

        return redirect()->route('imports.index')->with('status', 'Cancelled the import. Nothing was imported.');
    }

    // ---------------------------------------------------------------------
    // 4. The result, and undo

    public function show(Import $import, Balances $balances): View
    {
        self::statementOnly($import);

        $rows = $import->rows()->get();
        $accounts = $this->history->accountsOf($import);

        return view('imports.show', [
            'import' => $import,
            'accounts' => $accounts,
            'names' => $this->history->accountNames($import),
            'balances' => $accounts->mapWithKeys(fn (Account $a): array => [$a->id => $balances->current($a)]),
            'skipped' => $rows->where('status', RowStatus::DUPLICATE_SKIPPED)->values(),
            'kept' => $rows->where('status', RowStatus::DUPLICATE_KEPT)->values(),
            'alreadyRows' => $rows->where('status', RowStatus::ALREADY)->values(),
            'matched' => $rows->where('status', RowStatus::MATCHED)->values(),
            'unreadable' => $rows->where('status', RowStatus::UNREADABLE)->values(),
            'beforeOpening' => $rows->where('status', RowStatus::BEFORE_OPENING)->values(),
            'added' => $rows->whereIn('status', [RowStatus::ADDED, RowStatus::DUPLICATE_KEPT])->values(),
            'stillThere' => $import->transactions()->count(),
            'undoneBy' => $import->undone_by === null ? null : User::query()->whereKey($import->undone_by)->value('name'),
            'undo' => $import->isUndone() ? null : $this->imports->undoPreview($import),
        ]);
    }

    public function keepRow(Import $import, ImportRow $row): RedirectResponse
    {
        self::statementOnly($import);

        abort_unless($row->import_id === $import->id, 404);

        return $this->orBack(function () use ($import, $row): RedirectResponse {
            $transaction = $this->imports->keepAfterAll($row);

            return redirect()->route('imports.show', $import)->with('status', 'Imported '.$transaction->payee.' anyway.')
                ->with('status_detail', 'It is now a transaction of this import, '.$transaction->amount()->formatSigned().' on '.Show::shortDay($transaction->date).'.');
        });
    }

    public function confirmUndo(Import $import): View|RedirectResponse
    {
        self::statementOnly($import);

        if ($import->isUndone()) {
            return redirect()->route('imports.show', $import);
        }

        $rows = $import->rows()->whereIn('status', [RowStatus::ADDED, RowStatus::DUPLICATE_KEPT])->get();

        return view('imports.undo', [
            'import' => $import,
            'summary' => $this->imports->undoPreview($import),
            'names' => $this->history->accountNames($import),
            'by' => $import->user_id === null ? null : User::query()->whereKey($import->user_id)->value('name'),
            'first' => $rows->min(fn (ImportRow $r) => $r->date?->format('Y-m-d')),
            'last' => $rows->max(fn (ImportRow $r) => $r->date?->format('Y-m-d')),
            'matched' => $import->rows()->where('status', RowStatus::MATCHED)->count(),
        ]);
    }

    public function undo(Import $import): RedirectResponse
    {
        self::statementOnly($import);

        return $this->orBack(function () use ($import): RedirectResponse {
            $summary = $this->imports->undo($import);
            app(RecurringService::class)->refreshAll(DateOnly::today());

            return redirect()->route('imports.index')
                ->with('status', 'Undid the import of '.$import->file_name.': removed '.Show::count($summary->transactionCount, 'transaction').'.')
                ->with('status_detail', 'The change history keeps a record of the import and of the undo.');
        });
    }

    // ---------------------------------------------------------------------

    /** The step after choosing the file: matching, or straight to the review (KM8). */
    private function nextStep(PendingImport $pending, ImportPreview $preview): string
    {
        if ($preview->isFromApp()) {
            return route('imports.pending.categories', $pending->token);
        }

        if ($preview->format === 'csv') {
            return $preview->columns === null || $preview->needsColumnStep()
                ? route('imports.pending.columns', $pending->token)
                : route('imports.pending.review', $pending->token);
        }

        return $preview->canImport()
            ? route('imports.pending.review', $pending->token)
            : route('imports.pending.accounts', $pending->token);
    }

    /** The waiting file, or "not found" when it is gone or someone else's. */
    private function found(string $token): PendingImport
    {
        $pending = $this->pending->find($token, self::userId());

        abort_if($pending === null, 404);

        return $pending;
    }

    /** The waiting file read as CSV cells (its column names and rows), or null when it can't be. */
    private static function csv(PendingImport $pending): ?CsvFile
    {
        try {
            return (new CsvReader)->read($pending->bytes());
        } catch (KeepException) {
            return null;
        }
    }

    /** An investment activity file has its own pages (Keep 0.5): Plan › Investments › Activity › Imports. */
    private static function statementOnly(Import $import): void
    {
        abort_if($import->isActivityFile(), 404);
    }

    private static function userId(): ?int
    {
        $id = auth()->id();

        return $id === null ? null : (int) $id;
    }
}

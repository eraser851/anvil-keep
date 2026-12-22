<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\Imports\Csv\CsvFile;
use App\Imports\Csv\CsvReader;
use App\Imports\Csv\DateFormat;
use App\Imports\PendingImport;
use App\Imports\PendingImports;
use App\Invest\ActivityFiles\ActivityFile;
use App\Invest\ActivityFiles\ActivityFileGuesser;
use App\Invest\ActivityFiles\ActivityImport;
use App\Invest\ActivityFiles\ActivityMapping;
use App\Invest\ActivityFiles\ActivityMappings;
use App\Invest\ActivityFiles\MappingException;
use App\Invest\ActivityKind;
use App\Invest\DisplayOrder;
use App\Models\Account;
use App\Models\Category;
use App\Money\Currency;
use App\Support\KeepException;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Plan › Investments › Activity › Import (Keep 0.5, plan section G and step
 * 10, mockups YM26 to YM28): an investment account's activity file in three
 * steps, as a statement and a price file are:
 *
 * 1. choose the account and the file;
 * 2. the columns, the file's sign, what each action is in Keep, the category
 *    a stand-alone fee takes and the account transfers go to and come from,
 *    guessed and remembered for the account (skipped when the remembered
 *    columns fit the file);
 * 3. the review: every row of the file with what happens to it (imported,
 *    a duplicate, already in Keep, an unknown action, an unknown symbol,
 *    unreadable or refused, each with its reason), duplicates that can be
 *    imported anyway, values that can be typed for refused rows, and whether
 *    the whole file would be refused (selling more than is held...); then
 *    the button, which adds every row through App\Invest\ActivityService in
 *    one database transaction.
 *
 * Nothing is written before the button. The file waits in the data folder
 * ("pending-activity") between the steps, under a random name only its owner
 * can use (App\Imports\PendingImports). No network call is made.
 */
class ActivityImportController extends Controller
{
    /** The biggest file taken, in kilobytes. */
    private const MAX_KB = 5120;

    private readonly PendingImports $pending;

    public function __construct(
        private readonly ActivityMappings $mappings,
        private readonly ActivityImport $import,
        private readonly CategoryService $categories,
    ) {
        $this->pending = new PendingImports('pending-activity');
    }

    /** Step 1: the account and the file. */
    public function create(Request $request): View
    {
        return view('investments.import.create', [
            'accounts' => self::investmentAccounts(),
            'account' => (string) old('account', (string) $request->query('account', '')),
            'maxKb' => self::MAX_KB,
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $errors = [];
        $file = $request->file('file');
        $choice = (string) $request->input('account', '');
        $account = ctype_digit($choice) ? Account::query()->find((int) $choice) : null;

        if ($account === null || ! $account->kind->isInvestment()) {
            $errors['account'] = 'Choose the investment account the activity is in.';
        }

        if ($file === null || ! $file->isValid()) {
            $errors['file'] = $file === null ? 'Choose the file to import.' : 'The file did not arrive. Try choosing it again.';
        } elseif ($file->getSize() > self::MAX_KB * 1024) {
            $errors['file'] = 'The file is bigger than '.(self::MAX_KB / 1024).' MB. An activity file is usually much smaller: check that this is the right file.';
        }

        $bytes = $file === null || isset($errors['file']) ? '' : (string) $file->get();
        $csv = null;

        if (! isset($errors['file'])) {
            try {
                $csv = (new CsvReader)->read($bytes);

                if ($csv->dataRows() === []) {
                    $errors['file'] = 'This file has no rows in it.';
                }
            } catch (KeepException $e) {
                $errors['file'] = $e->getMessage();
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $token = $this->pending->put((string) $file->getClientOriginalName(), $bytes, $account->id, self::userId());
        $pending = $this->found($token);

        // Remembered columns that fit the file go straight to the review; its new actions are listed there.
        $remembered = $this->mappings->remembered($account->id)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);

        if ($remembered !== null) {
            $this->pending->choose($pending, ['mapping' => $remembered->toArray(), 'remember' => true, 'remembered' => true]);

            return redirect()->route('plan.investments.activity.import.review', $token);
        }

        return redirect()->route('plan.investments.activity.import.map', $token);
    }

    /** Step 2: the columns, the sign and the actions. */
    public function map(string $token): View
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $account = self::accountOf($pending);
        $chosen = self::chosenMapping($pending)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);
        $remembered = $this->mappings->remembered($account->id);
        $guess = app(ActivityFileGuesser::class)->guess($csv, $account->kind, Currency::current()->code, $this->mappings->rememberedActions($account->id));
        $base = $chosen ?? $remembered?->forColumns($csv->columnNames(), $csv->headerRow() !== null);
        $columns = $base?->columns ?? $guess['columns'];
        $inFile = ActivityFile::actionsIn($csv, $columns['action'] ?? null);
        $actions = [];

        foreach ($inFile as $action => $count) {
            $known = $base?->kindFor($action);
            $actions[$action] = $known ?? ($guess['actions'][$action] ?? '');
        }

        return view('investments.import.map', [
            'pending' => $pending,
            'account' => $account,
            'columns' => $columns,
            'format' => $base?->dateFormat ?? $guess['date_format'],
            'dateReason' => $base === null ? $guess['date_reason'] : null,
            'decimal' => $base?->decimalMark ?? $guess['decimal_mark'],
            'sign' => $base?->sign ?? $guess['sign'],
            'reason' => $base === null ? $guess['reason'] : null,
            'matched' => $base !== null ? ($chosen !== null ? 'As you chose' : 'As remembered for '.$account->name) : 'Matched by name',
            'inFile' => $inFile,
            'actions' => $actions,
            'unknown' => array_values(array_filter(array_keys($inFile), static fn (string $a): bool => ($base?->kindFor($a) ?? null) === null && ! in_array($a, array_keys(array_filter($guess['actions'])), true))),
            'names' => $csv->columnNames(),
            'hasHeader' => $csv->headerRow() !== null,
            'rawRows' => array_slice($csv->dataRows(), 0, 5, true),
            'rowCount' => count($csv->dataRows()),
            'formats' => DateFormat::cases(),
            'categories' => $this->categories->choosable(),
            'feeCategory' => $base?->feeCategoryId ?? self::defaultFeeCategory(),
            'others' => self::investmentAccounts()->reject(fn (Account $a): bool => $a->id === $account->id)->values(),
            'transferAccount' => $base?->transferAccountId,
            'remember' => (bool) ($pending->choices['remember'] ?? true),
        ]);
    }

    public function saveMap(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $account = self::accountOf($pending);
        $names = $csv->columnNames();
        $columns = [];

        foreach (array_keys(ActivityMapping::ROLES) as $role) {
            $value = trim((string) $request->input('col_'.$role, ''));
            $columns[$role] = $value !== '' && in_array($value, $names, true) ? $value : null;
        }

        $inFile = ActivityFile::actionsIn($csv, $columns['action']);
        $chosen = (array) $request->input('action', []);
        $actions = [];

        foreach (array_keys($inFile) as $i => $action) {
            $kind = (string) ($chosen[$i] ?? '');
            $actions[$action] = in_array($kind, ActivityMapping::KINDS, true) ? $kind : '';
        }

        // Actions mapped before, in files that had them, stay mapped.
        $actions += $this->mappings->rememberedActions($account->id);
        $errors = [];
        $fee = trim((string) $request->input('fee_category', ''));
        $feeCategory = ctype_digit($fee) && Category::query()->whereKey((int) $fee)->exists() ? (int) $fee : null;

        if ($fee !== '' && $feeCategory === null) {
            $errors['fee_category'] = 'Choose a category from the list.';
        }

        $other = trim((string) $request->input('transfer_account', ''));
        $transferAccount = ctype_digit($other) ? Account::query()->find((int) $other) : null;
        $transfers = array_intersect(array_intersect_key($actions, $inFile), ['transfer_out', 'transfer_in']) !== [];

        if ($transferAccount !== null && ($transferAccount->id === $account->id || ! $transferAccount->kind->isInvestment())) {
            $errors['transfer_account'] = 'Choose another of your investment accounts.';
        } elseif ($transfers && $transferAccount === null) {
            $errors['transfer_account'] = 'Choose the account the transfers go to and come from: a transfer\'s other half is added there.';
        }

        try {
            $mapping = new ActivityMapping(
                $names,
                $csv->headerRow() !== null,
                $columns,
                DateFormat::tryFrom((string) $request->input('format')) ?? DateFormat::YearMonthDay,
                $request->input('decimal') === ',' ? ',' : '.',
                $request->input('sign') === ActivityMapping::PLUS ? ActivityMapping::PLUS : ActivityMapping::MINUS,
                $actions,
                $feeCategory,
                $transferAccount?->id,
            );
        } catch (MappingException $e) {
            $errors[in_array($e->field, ['actions', 'sign'], true) ? $e->field : 'col_'.$e->field] ??= $e->getMessage();
        } catch (KeepException $e) {
            $errors['form'] ??= $e->getMessage();
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $this->pending->choose($pending, ['mapping' => $mapping->toArray(), 'remember' => $request->boolean('remember'), 'remembered' => false]);

        return redirect()->route('plan.investments.activity.import.review', $token);
    }

    /** Step 3: the review. */
    public function review(string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $mapping = self::chosenMapping($pending)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);

        if ($mapping === null) {
            return redirect()->route('plan.investments.activity.import.map', $token);
        }

        $account = self::accountOf($pending);
        $file = ActivityFile::read($csv, $mapping, $account, self::keepOf($pending->choices), self::valuesOf($pending->choices));

        return view('investments.import.review', [
            'pending' => $pending,
            'account' => $account,
            'mapping' => $mapping,
            'file' => $file,
            'counts' => $file->counts(),
            'refusal' => $this->import->check($file),
            'range' => $file->dateRange(),
            'other' => $mapping->transferAccountId === null ? null : Account::query()->find($mapping->transferAccountId),
            'remembered' => (bool) ($pending->choices['remembered'] ?? false),
        ]);
    }

    /** "Read the rows again": the duplicates ticked and the values typed, kept for the review. */
    public function saveReview(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $this->pending->choose($pending, self::reviewChoices($request));

        return redirect()->route('plan.investments.activity.import.review', $token);
    }

    public function commit(Request $request, string $token): RedirectResponse
    {
        $pending = $this->pending->choose($this->found($token), self::reviewChoices($request));
        $csv = self::csv($pending);
        $mapping = self::chosenMapping($pending)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);

        if ($mapping === null) {
            return redirect()->route('plan.investments.activity.import.map', $token);
        }

        $account = self::accountOf($pending);
        $file = ActivityFile::read($csv, $mapping, $account, self::keepOf($pending->choices), self::valuesOf($pending->choices));

        if ($file->errors !== []) {
            $messages = [];
            foreach ($file->errors as $line => $message) {
                $messages['values.'.$line] = $message;
            }

            return redirect()->route('plan.investments.activity.import.review', $token)->withErrors($messages);
        }

        try {
            ['made' => $made, 'file' => $imported] = $this->import->commit($file, [
                'file_name' => $pending->fileName,
                'bytes' => $pending->bytes(),
                'account_id' => $account->id,
                'token' => $pending->token,
                'mapping' => $mapping->toArray(),
            ]);
        } catch (KeepException $e) {
            return redirect()->route('plan.investments.activity.import.review', $token)->withErrors(['form' => $e->getMessage()]);
        }

        if ((bool) ($pending->choices['remember'] ?? true)) {
            $this->mappings->remember($account->id, $mapping);
        }

        $this->pending->forget($pending);
        $left = self::leftOut($imported);
        $asListed = $left === self::leftOut($file);
        $status = $made === []
            ? "Read {$pending->fileName}: nothing to import into {$account->name}."
            : sprintf('From %s: imported %s into %s.', $pending->fileName, Show::count(count($made), 'activity', 'activities'), $account->name);
        $detail = $left > 0 ? sprintf($asListed ? '%s left out, as the review listed.' : '%s left out.', Show::count($left, 'row')) : null;

        return redirect()->route('plan.investments.activity', ['account' => $account->id])->with('status', $status)->with('status_detail', $detail);
    }

    public function cancel(string $token): RedirectResponse
    {
        $pending = $this->pending->find($token, self::userId());

        if ($pending !== null) {
            $this->pending->forget($pending);
        }

        return redirect()->route('plan.investments.activity')->with('status', 'Cancelled the import. Nothing was added.');
    }

    // ---------------------------------------------------------------------

    private static function leftOut(ActivityFile $file): int
    {
        return count($file->rows) - $file->counts()[ActivityFile::IMPORT];
    }

    /** @return array{keep: list<int>, values: array<int, string>} */
    private static function reviewChoices(Request $request): array
    {
        $keep = [];
        foreach ((array) $request->input('keep', []) as $line => $ticked) {
            if (ctype_digit((string) $line) && (string) $ticked === '1') {
                $keep[] = (int) $line;
            }
        }

        $values = [];
        foreach ((array) $request->input('values', []) as $line => $typed) {
            if (ctype_digit((string) $line) && is_scalar($typed) && trim((string) $typed) !== '') {
                $values[(int) $line] = mb_substr(trim((string) $typed), 0, 40);
            }
        }

        return ['keep' => $keep, 'values' => $values];
    }

    /** @return list<int> */
    private static function keepOf(array $choices): array
    {
        return array_values(array_map('intval', (array) ($choices['keep'] ?? [])));
    }

    /** @return array<int, string> */
    private static function valuesOf(array $choices): array
    {
        $values = [];
        foreach ((array) ($choices['values'] ?? []) as $line => $typed) {
            $values[(int) $line] = (string) $typed;
        }

        return $values;
    }

    private function found(string $token): PendingImport
    {
        $pending = $this->pending->find($token, self::userId());

        abort_if($pending === null, 404);

        return $pending;
    }

    private static function csv(PendingImport $pending): CsvFile
    {
        try {
            return (new CsvReader)->read($pending->bytes());
        } catch (KeepException) {
            abort(404);
        }
    }

    private static function accountOf(PendingImport $pending): Account
    {
        $account = Account::query()->find((int) ($pending->choices['account_id'] ?? 0));

        abort_if($account === null || ! $account->kind->isInvestment(), 404);

        return $account;
    }

    private static function chosenMapping(PendingImport $pending): ?ActivityMapping
    {
        if (! isset($pending->choices['mapping']) || ! is_array($pending->choices['mapping'])) {
            return null;
        }

        try {
            return ActivityMapping::fromArray($pending->choices['mapping']);
        } catch (KeepException) {
            return null;
        }
    }

    /** Bills › Interest and fees, where a household has it: the category a broker's account fee usually takes. */
    private static function defaultFeeCategory(): ?int
    {
        $id = Category::query()->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->where('category_groups.name', 'Bills')->where('categories.name', 'Interest and fees')->whereNull('categories.retired_at')->value('categories.id');

        return $id === null ? null : (int) $id;
    }

    /** @return Collection<int, Account> */
    private static function investmentAccounts(): Collection
    {
        return DisplayOrder::accounts(Account::query()->active()->get()->filter(fn (Account $a): bool => $a->kind->isInvestment()));
    }

    private static function userId(): ?int
    {
        $id = auth()->id();

        return $id === null ? null : (int) $id;
    }

    /** The kinds a file's action can become, with their labels, as the actions step offers them. */
    public static function kindLabels(): array
    {
        $labels = [];

        foreach (ActivityMapping::KINDS as $kind) {
            $labels[$kind] = ActivityKind::from($kind)->label();
        }

        return $labels;
    }
}

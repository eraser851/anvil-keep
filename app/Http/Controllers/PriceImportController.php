<?php

namespace App\Http\Controllers;

use App\Imports\Csv\CsvFile;
use App\Imports\Csv\CsvReader;
use App\Imports\Csv\DateFormat;
use App\Imports\PendingImport;
use App\Imports\PendingImports;
use App\Invest\DisplayOrder;
use App\Invest\PriceFiles\PositionsChecks;
use App\Invest\PriceFiles\PositionsFile;
use App\Invest\PriceFiles\PriceFile;
use App\Invest\PriceFiles\PriceFileColumns;
use App\Invest\PriceFiles\PriceFileColumnsException;
use App\Invest\PriceFiles\PriceFileGuesser;
use App\Invest\PriceFiles\PriceFileMappings;
use App\Invest\Prices;
use App\Models\Account;
use App\Money\Currency;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Plan › Investments › Prices › Import (Keep 0.5, plan section F and step 9,
 * mockups YM31 and YM32): a price file (date, symbol, price) or a broker's
 * positions file (symbol, quantity, price or value, for one account on one
 * day), in steps as a statement is: choose the file; match its columns, with
 * the file's first rows, when no remembered columns fit it; the preview, which
 * lists every row that isn't simply added (unknown symbols and unreadable rows
 * with their reasons, prices that replace others) and, for a positions file,
 * the check of every quantity against Keep's lots; then the button. Nothing
 * is written before the button, and a positions file never changes an
 * activity or a lot.
 *
 * The file waits in the data folder ("pending-prices") between the steps,
 * under a random name only its owner can use (App\Imports\PendingImports).
 */
class PriceImportController extends Controller
{
    /** The biggest file taken, in kilobytes. */
    private const MAX_KB = 5120;

    private readonly PendingImports $pending;

    public function __construct(
        private readonly Prices $prices,
        private readonly PriceFileMappings $mappings,
    ) {
        $this->pending = new PendingImports('pending-prices');
    }

    public function create(Request $request): View
    {
        return view('investments.prices.import', [
            'kind' => old('kind', $request->query('kind') === PriceFileColumns::POSITIONS ? PriceFileColumns::POSITIONS : PriceFileColumns::PRICES),
            'accounts' => self::investmentAccounts(),
            'account' => (string) old('account', (string) $request->query('account', '')),
            'date' => (string) old('date', DateOnly::today()->format('Y-m-d')),
            'maxKb' => self::MAX_KB,
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $kind = $request->input('kind') === PriceFileColumns::POSITIONS ? PriceFileColumns::POSITIONS : PriceFileColumns::PRICES;
        $errors = [];
        $file = $request->file('file');
        $accountId = null;
        $date = null;

        if ($file === null || ! $file->isValid()) {
            $errors['file'] = $file === null ? 'Choose the file to import.' : 'The file did not arrive. Try choosing it again.';
        } elseif ($file->getSize() > self::MAX_KB * 1024) {
            $errors['file'] = 'The file is bigger than '.(self::MAX_KB / 1024).' MB. A price or positions file is usually much smaller: check that this is the right file.';
        }

        if ($kind === PriceFileColumns::POSITIONS) {
            $choice = (string) $request->input('account', '');
            $account = ctype_digit($choice) ? Account::query()->find((int) $choice) : null;

            if ($account === null || ! $account->kind->isInvestment()) {
                $errors['account'] = 'Choose the investment account the positions are in.';
            } else {
                $accountId = $account->id;
            }

            try {
                $typed = trim((string) $request->input('date', ''));
                $date = $typed === '' ? null : DateOnly::text($typed);
            } catch (InvalidArgumentException) {
                $date = null;
            }

            if ($date === null) {
                $errors['date'] = 'Enter the day the positions are for, as the file or the broker\'s page says.';
            }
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

        $token = $this->pending->put((string) $file->getClientOriginalName(), $bytes, $accountId, self::userId());
        $pending = $this->pending->choose($this->found($token), ['kind' => $kind, 'date' => $date]);

        // Remembered columns that fit the file go straight to the preview.
        $remembered = $this->mappings->remembered($kind, $accountId)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);

        if ($remembered !== null) {
            $this->pending->choose($pending, ['columns' => $remembered->toArray(), 'remember' => true, 'remembered' => true]);

            return redirect()->route('plan.investments.prices.import.preview', $token);
        }

        return redirect()->route('plan.investments.prices.import.columns', $token);
    }

    public function columns(string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $kind = self::kindOf($pending);
        $chosen = self::chosenColumns($pending);
        $guess = null;
        $problem = null;

        try {
            $guess = app(PriceFileGuesser::class)->guess($csv, $kind, Currency::current()->code);
        } catch (KeepException $e) {
            $problem = $e->getMessage();
        }

        $columns = $chosen ?? $guess['columns'] ?? null;

        return view('investments.prices.columns', [
            'pending' => $pending,
            'kind' => $kind,
            'account' => Account::query()->find($pending->choices['account_id'] ?? 0),
            'date' => $pending->choices['date'] ?? null,
            'columns' => $columns,
            'reason' => $chosen === null ? ($guess['reason'] ?? null) : null,
            'dateReason' => $guess['date_reason'] ?? null,
            'names' => $csv->columnNames(),
            'hasHeader' => $csv->headerRow() !== null,
            'rawRows' => array_slice($csv->dataRows(), 0, 5, true),
            'rowCount' => count($csv->dataRows()),
            'formats' => DateFormat::cases(),
            'remember' => (bool) ($pending->choices['remember'] ?? true),
            'problem' => $problem,
        ]);
    }

    public function saveColumns(Request $request, string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $kind = self::kindOf($pending);
        $names = $csv->columnNames();
        $pick = static function (string $field) use ($request, $names): ?string {
            $value = trim((string) $request->input($field, ''));

            return $value !== '' && in_array($value, $names, true) ? $value : null;
        };

        try {
            $columns = new PriceFileColumns(
                $kind,
                $names,
                $csv->headerRow() !== null,
                (string) $pick('symbol'),
                $kind === PriceFileColumns::PRICES ? $pick('date') : null,
                DateFormat::tryFrom((string) $request->input('format')) ?? DateFormat::YearMonthDay,
                $pick('price'),
                $kind === PriceFileColumns::POSITIONS ? $pick('quantity') : null,
                $kind === PriceFileColumns::POSITIONS ? $pick('value') : null,
                $request->input('decimal') === ',' ? ',' : '.',
            );
        } catch (PriceFileColumnsException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        } catch (KeepException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        $this->pending->choose($pending, ['columns' => $columns->toArray(), 'remember' => $request->boolean('remember'), 'remembered' => false]);

        return redirect()->route('plan.investments.prices.import.preview', $token);
    }

    public function preview(string $token): View|RedirectResponse
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $kind = self::kindOf($pending);
        $columns = self::chosenColumns($pending)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);

        if ($columns === null) {
            return redirect()->route('plan.investments.prices.import.columns', $token);
        }

        $common = [
            'pending' => $pending,
            'columns' => $columns,
            'rowCount' => count($csv->dataRows()),
            'remembered' => (bool) ($pending->choices['remembered'] ?? false),
        ];

        if ($kind === PriceFileColumns::PRICES) {
            $file = PriceFile::read($csv, $columns);

            return view('investments.prices.preview-prices', $common + [
                'file' => $file,
                'counts' => $file->counts(),
                'bySecurity' => $file->bySecurity(),
            ]);
        }

        $account = Account::query()->findOrFail((int) ($pending->choices['account_id'] ?? 0));

        try {
            $file = PositionsFile::read($csv, $columns, $account->id, (string) $pending->choices['date']);
        } catch (KeepException $e) {
            return redirect()->route('plan.investments.prices')->withErrors(['form' => $e->getMessage()]);
        }

        return view('investments.prices.preview-positions', $common + [
            'file' => $file,
            'account' => $account,
        ]);
    }

    public function commit(string $token): RedirectResponse
    {
        $pending = $this->found($token);
        $csv = self::csv($pending);
        $kind = self::kindOf($pending);
        $columns = self::chosenColumns($pending)?->forColumns($csv->columnNames(), $csv->headerRow() !== null);

        if ($columns === null) {
            return redirect()->route('plan.investments.prices.import.columns', $token);
        }

        $accountId = isset($pending->choices['account_id']) ? (int) $pending->choices['account_id'] : null;

        try {
            if ($kind === PriceFileColumns::PRICES) {
                $file = PriceFile::read($csv, $columns);
                $counts = $this->prices->apply($file->toApply(), Prices::PRICE_CSV, $pending->fileName);
                $status = self::summary($counts, $pending->fileName);
                $detail = $file->counts()[PriceFile::UNKNOWN] + $file->counts()[PriceFile::UNREADABLE] + $file->counts()[PriceFile::CONFLICT] > 0
                    ? sprintf('%s skipped, as the preview listed.', Show::count($file->counts()[PriceFile::UNKNOWN] + $file->counts()[PriceFile::UNREADABLE] + $file->counts()[PriceFile::CONFLICT], 'row'))
                    : null;
            } else {
                $file = PositionsFile::read($csv, $columns, (int) $accountId, (string) $pending->choices['date']);
                $counts = $this->prices->apply($file->toApply(), Prices::POSITIONS_CSV, $pending->fileName);
                // Keep 0.5, step 11: the file's quantities kept, so Holdings can warn of a difference (worked out again there).
                $kept = app(PositionsChecks::class)->remember((int) $accountId, $pending->fileName, $file);
                $status = self::summary($counts, $pending->fileName);
                $differ = count($file->differences()) + count($file->missing);
                $detail = $differ === 0
                    ? 'Every quantity in the file is the same as Keep\'s.'
                    : sprintf('%s from Keep\'s, as the check listed. Keep never changes a lot to match a file: look for an activity that is missing or typed differently.', $differ === 1 ? 'One quantity differs' : $differ.' quantities differ');
                // Decision (yyy): a file too large to keep its quantities says so, in plain words.
                if (! $kept) {
                    $detail .= ' The file is too large for Keep to keep its quantities to compare later, so Holdings will not warn of a difference from it; its prices were still imported.';
                }
            }
        } catch (KeepException $e) {
            return redirect()->route('plan.investments.prices.import.preview', $token)->withErrors(['form' => $e->getMessage()]);
        }

        if ((bool) ($pending->choices['remember'] ?? true)) {
            $this->mappings->remember($columns, $kind === PriceFileColumns::POSITIONS ? $accountId : null);
        }

        $this->pending->forget($pending);

        return redirect()->route('plan.investments.prices')->with('status', $status)->with('status_detail', $detail);
    }

    public function cancel(string $token): RedirectResponse
    {
        $pending = $this->pending->find($token, self::userId());

        if ($pending !== null) {
            $this->pending->forget($pending);
        }

        return redirect()->route('plan.investments.prices')->with('status', 'Cancelled the import. No price was changed.');
    }

    /** @param  array{added: int, replaced: int, same: int}  $counts */
    private static function summary(array $counts, string $fileName): string
    {
        if ($counts['added'] + $counts['replaced'] === 0) {
            return "Read {$fileName}: no price changed.";
        }

        $parts = [];
        if ($counts['added'] > 0) {
            $parts[] = 'added '.Show::count($counts['added'], 'price');
        }
        if ($counts['replaced'] > 0) {
            $parts[] = 'replaced '.Show::count($counts['replaced'], 'price');
        }

        return 'From '.$fileName.': '.implode(' and ', $parts).'.';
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

    private static function kindOf(PendingImport $pending): string
    {
        return ($pending->choices['kind'] ?? null) === PriceFileColumns::POSITIONS ? PriceFileColumns::POSITIONS : PriceFileColumns::PRICES;
    }

    private static function chosenColumns(PendingImport $pending): ?PriceFileColumns
    {
        if (! isset($pending->choices['columns']) || ! is_array($pending->choices['columns'])) {
            return null;
        }

        try {
            return PriceFileColumns::fromArray($pending->choices['columns']);
        } catch (KeepException) {
            return null;
        }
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
}

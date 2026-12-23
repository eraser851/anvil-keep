<?php

namespace App\Http\Controllers;

use App\Export\BudgetCsv;
use App\Export\CategoryCsv;
use App\Export\TransactionCsv;
use App\Http\Controllers\Concerns\ChoosesWhose;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\People\WhoseList;
use App\Support\Show;
use App\Transactions\TransactionList;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Getting your data out (Keep 0.3, plan decision W7; mockup questions WM14):
 * the transactions shown in the list (its filters) or every transaction, by
 * split line or by transaction; budgets by month; and categories, each as a
 * CSV file that opens in any spreadsheet and never runs a cell as a formula.
 * The file is the page's answer, so it works without JavaScript.
 */
class ExportController extends Controller
{
    use ChoosesWhose;

    public function __construct(private readonly TransactionList $list) {}

    public function create(Request $request): View
    {
        $filters = $this->filters($request);
        $first = Transaction::query()->min('date');

        return view('export.create', [
            'filters' => $filters,
            'listWords' => $this->describe($filters),
            'listCount' => $this->query($filters)->count(),
            'allCount' => Transaction::query()->count(),
            'first' => $first,
            'preview' => $this->preview($filters),
        ]);
    }

    public function download(Request $request, BudgetCsv $budgets, CategoryCsv $categories): Response
    {
        $what = (string) $request->query('what', 'list');
        $filters = $this->filters($request);
        $mode = $request->query('split') === TransactionCsv::BY_TRANSACTION ? TransactionCsv::BY_TRANSACTION : TransactionCsv::BY_LINE;

        [$contents, $name] = match ($what) {
            'budgets' => [$budgets->write(BudgetCsv::thisMonth())['contents'], 'keep-budgets.csv'],
            'categories' => [$categories->write()['contents'], 'keep-categories.csv'],
            'all' => [(new TransactionCsv)->write($this->query([]), $mode)['contents'], 'keep-transactions-all.csv'],
            default => [(new TransactionCsv)->write($this->query($filters), $mode)['contents'], $this->fileName($filters)],
        };

        return response($contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The list's filters from the address: an account, a category (or "none"),
     * a month (or all of them), and a search.
     *
     * @return array{account?: int, category?: int|string, month?: string, q?: string, whose?: string}
     */
    private function filters(Request $request): array
    {
        $filters = [];
        $account = $request->query('account');
        $category = $request->query('category');
        $month = $request->query('month');
        $search = trim((string) $request->query('q', ''));

        if (is_scalar($account) && ctype_digit((string) $account) && Account::query()->whereKey((int) $account)->exists()) {
            $filters['account'] = (int) $account;
        }

        if ($category === TransactionList::NEEDS_CATEGORY || $request->boolean('uncategorized')) {
            $filters['category'] = TransactionList::NEEDS_CATEGORY;
        } elseif (is_scalar($category) && ctype_digit((string) $category) && Category::query()->whereKey((int) $category)->exists()) {
            $filters['category'] = (int) $category;
        }

        if (is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
            $filters['month'] = $month;
        }

        if ($search !== '' && mb_strlen($search) <= 100) {
            $filters['q'] = $search;
        }

        return $filters + $this->whose($request)['whoseQuery'];
    }

    /** @param array{account?: int, category?: int|string, month?: string, q?: string, whose?: string} $filters */
    private function query(array $filters): Builder
    {
        [$year, $month] = isset($filters['month']) ? array_map('intval', explode('-', $filters['month'])) : [null, null];

        return $this->list->query($year, $month, $filters['account'] ?? null, $filters['category'] ?? null, $filters['q'] ?? null, null, bothSides: true, whose: app(WhoseList::class)->find($filters['whose'] ?? null));
    }

    /** "Everyday Checking, October 2026, Food › Groceries, “coffee”", or "all accounts, all months". */
    private function describe(array $filters): string
    {
        $parts = [
            isset($filters['account']) ? (string) Account::query()->whereKey($filters['account'])->value('name') : (isset($filters['whose']) ? Str::ucfirst(app(WhoseList::class)->find($filters['whose'])->accountsOf()) : 'All accounts'),
            isset($filters['month']) ? CarbonImmutable::createFromFormat('!Y-m', $filters['month'], 'UTC')->format('F Y') : 'all months',
        ];

        if (($filters['category'] ?? null) === TransactionList::NEEDS_CATEGORY) {
            $parts[] = 'those that need a category';
        } elseif (isset($filters['category'])) {
            $parts[] = Category::query()->with('group')->find($filters['category'])?->label();
        }

        if (isset($filters['q'])) {
            $parts[] = 'matching “'.$filters['q'].'”';
        }

        return implode(', ', array_filter($parts));
    }

    /** keep-transactions-2026-10.csv, keep-transactions-2026-10-everyday-checking.csv... */
    private function fileName(array $filters): string
    {
        $parts = ['keep-transactions', $filters['month'] ?? 'all-months'];

        if (isset($filters['account'])) {
            $parts[] = Str::slug((string) Account::query()->whereKey($filters['account'])->value('name')) ?: 'account';
        } elseif (isset($filters['whose'])) {
            $parts[] = Str::slug(app(WhoseList::class)->find($filters['whose'])->label) ?: 'person-'.$filters['whose'];
        }

        return implode('-', $parts).'.csv';
    }

    /**
     * The first lines of the list's file, as text (mockup export-file).
     *
     * @return list<string>
     */
    private function preview(array $filters): array
    {
        $file = (new TransactionCsv)->write($this->query($filters)->limit(3))['contents'];
        $lines = explode("\r\n", substr($file, strlen("\xEF\xBB\xBF")));

        return array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
    }

    /** For the view: "November 1, 2025". */
    public static function day(?string $date): string
    {
        return $date === null ? '' : Show::day($date);
    }
}

<?php

namespace App\Http\Controllers;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Imports\Csv\CsvColumns;
use App\Imports\ImportHistory;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\AmountEntry;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Accounts (plan item 4): the list by kind, one account's page with its
 * balance on any day and its transactions with the balance after each
 * (plan item 9, mockup question KM21), and adding, editing, archiving,
 * restoring and deleting. An account is archived, never deleted, while it
 * holds transactions; archiving one with a balance needs a confirmation that
 * names the amount (KM20).
 */
class AccountController extends Controller
{
    use RefusesPlainly;

    /** Transactions per page on an account's page, as the mockups show them. */
    private const PER_PAGE = 25;

    public function __construct(
        private readonly AccountService $accounts,
        private readonly Balances $balances,
        private readonly ImportHistory $imports,
    ) {}

    public function index(): View
    {
        $today = now();
        $archived = Account::query()->whereNotNull('archived_at')->orderBy('archived_at')->orderBy('id')->get();

        return view('accounts.index', [
            'today' => $today,
            'groups' => $this->balances->byKind($today),
            'archived' => $archived,
            'archivedBalances' => $archived->mapWithKeys(fn (Account $a): array => [$a->id => $this->balances->current($a)]),
            'counts' => self::transactionCounts(),
            'lastImports' => $this->imports->lastByAccount(),
        ]);
    }

    public function create(): View
    {
        return view('accounts.form', [
            'account' => null,
            'kinds' => AccountKind::cases(),
            'values' => [
                'name' => old('name', ''),
                'kind' => old('kind', AccountKind::Checking->value),
                // The end of last month, as the mockups' form starts: then this month's statement goes on top.
                'opened_on' => old('opened_on', now()->startOfMonth()->subDay()->format('Y-m-d')),
                'opening' => old('opening', ''),
                'opening_sign' => old('opening_sign', 'have'),
                'institution' => old('institution', ''),
                'last4' => old('last4', ''),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->orBack(function () use ($data): RedirectResponse {
            $account = $this->accounts->add(
                $data['name'],
                AccountKind::from($data['kind']),
                AmountEntry::balance((string) ($data['opening'] ?? ''), $data['opening_sign'] === 'owe'),
                $data['opened_on'],
                $data['institution'] ?? null,
                $data['last4'] ?? null,
            );

            // An install's first account is a good moment for the starter categories, if they are not there yet.
            app(CategoryService::class)->installStarterSet();

            return redirect()->route('accounts.show', $account)->with('status', "Added {$account->name}.");
        });
    }

    public function show(Request $request, Account $account): View
    {
        $today = now();
        $on = self::day($request->query('on'));
        $all = $this->balances->running($account);
        $months = self::months($all);
        $month = self::chosenMonth($request->query('month'), $months, $today);
        $search = trim((string) $request->query('q', ''));
        $uncategorized = $request->boolean('uncategorized');

        try {
            $amount = $search === '' ? null : AmountParser::parse($search);
        } catch (AmountException) {
            $amount = null;
        }

        $rows = array_values(array_filter($all, static function (array $row) use ($month, $search, $amount, $uncategorized): bool {
            /** @var Transaction $t */
            $t = $row['transaction'];

            if ($month !== null && $t->date->format('Y-m') !== $month) {
                return false;
            }

            if ($uncategorized && ($t->category_id !== null || $t->isTransfer())) {
                return false;
            }

            if ($search === '') {
                return true;
            }

            // Part of the payee, the bank's text or the memo, or the amount ("64.00"), as Spending's search.
            $text = mb_strtolower($t->payee.' '.$t->bank_text.' '.$t->memo);

            return str_contains($text, mb_strtolower($search)) || ($amount !== null && ! $amount->isZero() && abs($t->amount_minor) === $amount->abs()->minor());
        }));

        $page = max(1, (int) $request->query('page', 1));
        $total = count($rows);
        $shown = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $monthStart = $month !== null ? CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC') : $today;
        $flow = $this->balances->accountMonth($account, (int) $monthStart->format('Y'), (int) $monthStart->format('n'));
        $last = $this->imports->lastFor($account);

        $needCategory = count(array_filter($all, static fn (array $r): bool => ($month === null || $r['transaction']->date->format('Y-m') === $month) && $r['transaction']->category_id === null && ! $r['transaction']->isTransfer()));

        (new EloquentCollection(array_column($shown, 'transaction')))->load(['category.group', 'peer.account']);

        return view('accounts.show', [
            'account' => $account,
            'today' => $today,
            'balanceToday' => $this->balances->current($account),
            'on' => $on,
            'balanceOn' => $on === null ? null : $this->balances->on($account, $on),
            'flow' => $flow,
            'flowMonth' => $monthStart,
            'lastImport' => $last,
            'lastImportAdded' => $last === null ? 0 : $last->added_count,
            'csvColumns' => $account->csvMapping === null ? null : CsvColumns::fromArray(json_decode($account->csvMapping->mapping, true, 512, JSON_THROW_ON_ERROR)),
            'csvSavedAt' => $account->csvMapping?->updated_at,
            'ofxIds' => $account->ofxIds()->orderBy('id')->get(),
            'months' => $months,
            'month' => $month,
            'search' => $search,
            'uncategorized' => $uncategorized,
            'needCategory' => $needCategory,
            'rows' => $shown,
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'categories' => app(CategoryService::class)->choosable(),
        ]);
    }

    public function edit(Account $account): View
    {
        $opening = $account->openingBalance();

        return view('accounts.form', [
            'account' => $account,
            'kinds' => AccountKind::cases(),
            'values' => [
                'name' => old('name', $account->name),
                'kind' => old('kind', $account->kind->value),
                'opened_on' => old('opened_on', $account->opening_date->format('Y-m-d')),
                'opening' => old('opening', $opening->abs()->toPlainString()),
                'opening_sign' => old('opening_sign', $opening->isNegative() ? 'owe' : 'have'),
                'institution' => old('institution', (string) $account->institution),
                'last4' => old('last4', (string) $account->last_four),
            ],
            'count' => $account->transactions()->count(),
            'balance' => $this->balances->current($account),
            'archiveWarning' => $this->accounts->archiveWarning($account),
            'ofxIds' => $account->ofxIds()->orderBy('id')->get(),
            'csvColumns' => $account->csvMapping === null ? null : CsvColumns::fromArray(json_decode($account->csvMapping->mapping, true, 512, JSON_THROW_ON_ERROR)),
            'csvSavedAt' => $account->csvMapping?->updated_at,
        ]);
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->orBack(function () use ($account, $data): RedirectResponse {
            $this->accounts->update($account, [
                'name' => $data['name'],
                'kind' => AccountKind::from($data['kind']),
                'opening_balance' => AmountEntry::balance((string) ($data['opening'] ?? ''), $data['opening_sign'] === 'owe'),
                'opening_date' => $data['opened_on'],
                'institution' => $data['institution'] ?? null,
                'last_four' => $data['last4'] ?? null,
            ]);

            return redirect()->route('accounts.show', $account)->with('status', "Saved {$account->name}.");
        });
    }

    public function archive(Request $request, Account $account): RedirectResponse
    {
        return $this->orBack(function () use ($request, $account): RedirectResponse {
            $this->accounts->archive($account, $request->boolean('confirm'));

            return redirect()->route('accounts.index')->with('status', "Archived {$account->name}.")
                ->with('status_detail', 'Its transactions stay, and you can restore it at any time from the archived accounts below.');
        });
    }

    public function restore(Account $account): RedirectResponse
    {
        $this->accounts->restore($account);

        return redirect()->route('accounts.show', $account)->with('status', "Restored {$account->name}.");
    }

    public function destroy(Account $account): RedirectResponse
    {
        return $this->orBack(function () use ($account): RedirectResponse {
            $name = $account->name;
            $this->accounts->delete($account);

            return redirect()->route('accounts.index')->with('status', "Deleted {$name}.");
        });
    }

    public function forgetIds(Account $account): RedirectResponse
    {
        $count = $this->accounts->forgetOfxIds($account);

        return redirect()->route('accounts.edit', $account)->with('status', $count === 0 ? 'There were no bank ids to forget.' : 'Forgot the bank ids. The next OFX or QFX file for this account asks which account it is for.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::enum(AccountKind::class)],
            'opened_on' => ['required', 'date_format:Y-m-d'],
            'opening' => ['nullable', 'string', 'max:40'],
            'opening_sign' => ['required', Rule::in(['have', 'owe'])],
            'institution' => ['nullable', 'string', 'max:100'],
            'last4' => ['nullable', 'regex:/^\d{4}$/'],
        ], [
            'name.required' => 'Give the account a name.',
            'name.max' => 'Keep the name to 100 characters.',
            'opened_on.required' => 'Choose the day of the opening balance.',
            'opened_on.date_format' => 'Choose the day of the opening balance.',
            'last4.regex' => 'Enter only the last four digits. Keep never asks for a full account number.',
            'institution.max' => 'Keep the bank or card company to 100 characters.',
        ]);
    }

    /**
     * How many transactions each account holds: account id => count.
     *
     * @return array<int, int>
     */
    public static function transactionCounts(): array
    {
        return Transaction::query()->groupBy('account_id')->select('account_id', DB::raw('count(*) as total'))->pluck('total', 'account_id')
            ->map(static fn (mixed $count): int => (int) $count)->all();
    }

    /** A day from the address (?on=2026-09-30), or null. */
    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return DateOnly::text($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The months that have transactions, newest first: "2026-10" => "October 2026".
     *
     * @param  list<array{transaction: Transaction}>  $rows
     * @return array<string, string>
     */
    public static function months(array $rows): array
    {
        $months = [];

        foreach ($rows as $row) {
            $key = $row['transaction']->date->format('Y-m');
            $months[$key] ??= $row['transaction']->date->format('F Y');
        }

        krsort($months);

        return $months;
    }

    /** The month chosen, "all" as null; by default this month, or the newest month that has transactions. */
    public static function chosenMonth(mixed $value, array $months, DateTimeInterface $today): ?string
    {
        if ($value === 'all') {
            return null;
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
            return $value;
        }

        $current = $today->format('Y-m');

        if ($months === [] || isset($months[$current])) {
            return $current;
        }

        return array_key_first($months);
    }
}

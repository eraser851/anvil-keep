<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\BalanceGroup;
use App\Balances\Balances;
use App\Categories\CategoryService;
use App\History\Describe;
use App\Http\Controllers\Concerns\ChoosesWhose;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Imports\Csv\CsvColumns;
use App\Imports\ImportHistory;
use App\Invest\HoldingMethods;
use App\Invest\LotMethod;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\Security;
use App\Models\Transaction;
use App\Money\AmountEntry;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\People\Whose;
use App\People\WhoseList;
use App\Reconcile\ReconciliationService;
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
 * holds transactions; archiving one with a balance asks for the day it
 * closed (KM20, as Keep 0.3's plan decision W3 changed it).
 *
 * The account's page reads only the page of transactions it shows, with
 * the filters in the database (Keep 0.3, plan decision W5).
 */
class AccountController extends Controller
{
    use ChoosesWhose;
    use RefusesPlainly;

    /** Transactions per page on an account's page, as the mockups show them. */
    private const PER_PAGE = 25;

    public function __construct(
        private readonly AccountService $accounts,
        private readonly Balances $balances,
        private readonly ImportHistory $imports,
    ) {}

    public function index(Request $request): View
    {
        $choice = $this->whose($request);
        $whose = $choice['whose'];
        $today = DateOnly::today();
        $archived = $whose->accounts(Account::query())->whereNotNull('archived_at')->orderBy('archived_at')->orderBy('id')->get();

        return view('accounts.index', [
            'today' => $today,
            'groups' => $groups = $this->balances->byKind($today, $whose),
            // Keep 0.7 (mockup accounts-whose): with a choice to make, each choice's total, and whose each account is.
            'totals' => $choice['whoseChoices'] !== [] && $whose->isEveryone() ? self::totals($groups, $choice['whoseChoices']) : [],
            'archived' => $archived,
            'archivedBalances' => $archived->mapWithKeys(fn (Account $a): array => [$a->id => $this->balances->current($a)]),
            'counts' => self::transactionCounts(),
            'lastImports' => $this->imports->lastByAccount(),
        ] + $choice);
    }

    public function create(): View
    {
        return view('accounts.form', [
            'account' => null,
            'kinds' => AccountKind::cases(),
            'owners' => self::owners(null),
            'values' => [
                'whose' => old('whose', Whose::SHARED),
                'name' => old('name', ''),
                'kind' => old('kind', AccountKind::Checking->value),
                'tax_advantaged' => (bool) old('tax_advantaged', false),
                // The end of last month, as the mockups' form starts: then this month's statement goes on top.
                'opened_on' => old('opened_on', Clock::monthStart()->subDay()->format('Y-m-d')),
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
                (bool) ($data['tax_advantaged'] ?? false),
                self::ownerId($data['whose'] ?? null),
            );

            // An install's first account is a good moment for the starter categories, if they are not there yet.
            app(CategoryService::class)->installStarterSet();

            return redirect()->route('accounts.show', $account)->with('status', "Added {$account->name}.");
        });
    }

    public function show(Request $request, Account $account): View
    {
        $today = DateOnly::today();
        $on = self::day($request->query('on'));
        $months = self::monthsOf($account);
        $month = self::chosenMonth($request->query('month'), $months, $today);
        $search = trim((string) $request->query('q', ''));
        $uncategorized = $request->boolean('uncategorized');

        try {
            $amount = $search === '' ? null : AmountParser::parse($search);
        } catch (AmountException) {
            $amount = null;
        }

        $inMonth = static fn ($q) => $month === null ? $q : $q->whereBetween('date', [$month.'-01', CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')->endOfMonth()->format('Y-m-d')]);
        $filtered = $inMonth(Transaction::query()->where('account_id', $account->id))
            ->when($uncategorized, fn ($q) => $q->whereNull('category_id')->whereNull('transfer_peer_id')->whereNull('investment_activity_id'))
            // Part of the payee, the bank's text or the memo, or the amount ("64.00"), as Spending's search.
            ->when($search !== '', function ($q) use ($search, $amount): void {
                $q->where(function ($q) use ($search, $amount): void {
                    $like = '%'.mb_strtolower($search).'%';
                    $q->whereRaw('lower(payee) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(bank_text, \'\')) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(memo, \'\')) like ?', [$like]);

                    if ($amount !== null && ! $amount->isZero()) {
                        $q->orWhereIn('amount_minor', [$amount->abs()->minor(), -$amount->abs()->minor()]);
                    }
                });
            });

        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $filtered)->count();
        $shown = $this->balances->runningFor($account, (clone $filtered)->orderByDesc('date')->orderByDesc('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get());
        $monthStart = $month !== null ? CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC') : $today;
        $flow = $this->balances->accountMonth($account, (int) $monthStart->format('Y'), (int) $monthStart->format('n'));
        $last = $this->imports->lastFor($account);

        $needCategory = $inMonth(Transaction::query()->where('account_id', $account->id))->whereNull('category_id')->whereNull('transfer_peer_id')->whereNull('investment_activity_id')->count();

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
            // Keep 0.4 (X10 to X13): a loan's or a card's terms, its place in the plan tracked.
            'debt' => DebtController::accountPanel($account, $today->format('Y-m-d')),
        ] + $this->reconciling($account));
    }

    /**
     * The account's statements (Keep 0.3, W6; mockups recon-finished,
     * recon-resume and recon-changed): an unfinished reconciliation with its
     * figures, the statements reconciled (any changed since, and by how much
     * it no longer adds up), and the history of reconciling it.
     *
     * @return array<string, mixed>
     */
    private function reconciling(Account $account): array
    {
        $service = app(ReconciliationService::class);
        $open = $service->open($account);
        $statements = $service->statements($account);
        $changed = array_values(array_filter($statements, static fn (array $s): bool => $s['reconciliation']->isChangedSince()));
        $entries = HistoryEntry::query()->where('subject_type', 'reconciliation')->where('account_id', $account->id)
            ->orderByDesc('happened_at')->orderByDesc('id')->limit(8)->get();

        return [
            'openReconciliation' => $open,
            'openFigures' => $open === null ? null : $service->figures($open),
            'openWorked' => $open === null ? null : CarbonImmutable::parse((string) (HistoryEntry::query()->where('subject_type', 'reconciliation')->where('subject_id', $open->id)->max('happened_at') ?? $open->started_at), 'UTC'),
            'statements' => $statements,
            'changedStatements' => $changed,
            'notReconciled' => $statements === [] ? null : $service->notReconciled($account),
            'reconcileHistory' => Describe::entries($entries),
        ];
    }

    public function edit(Account $account): View
    {
        $opening = $account->openingBalance();

        return view('accounts.form', [
            'account' => $account,
            'kinds' => AccountKind::cases(),
            'owners' => self::owners($account),
            'values' => [
                'whose' => old('whose', $account->owner_user_id === null ? Whose::SHARED : (string) $account->owner_user_id),
                'name' => old('name', $account->name),
                'kind' => old('kind', $account->kind->value),
                'tax_advantaged' => (bool) old('tax_advantaged', $account->tax_advantaged),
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
            'methods' => $account->kind->isInvestment() ? self::holdingMethods($account) : [],
            'activityCount' => DB::table('investment_activities')->where('account_id', $account->id)->orWhere('other_account_id', $account->id)->count(),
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
                'tax_advantaged' => (bool) ($data['tax_advantaged'] ?? false),
            ] + (isset($data['whose']) ? ['owner_user_id' => self::ownerId($data['whose'])] : []));

            return redirect()->route('accounts.show', $account)->with('status', "Saved {$account->name}.");
        });
    }

    public function archive(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate(['closed_on' => ['nullable', 'date_format:Y-m-d']], ['closed_on.date_format' => 'Enter the day it closed.']);

        return $this->orBack(function () use ($data, $account): RedirectResponse {
            $this->accounts->archive($account, $data['closed_on'] ?? null);

            return redirect()->route('accounts.index')->with('status', "Archived {$account->name}.")
                ->with('status_detail', 'Its transactions stay and still count in the months they happened. You can restore it at any time from the archived accounts below.');
        }, 'closed_on');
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
            'tax_advantaged' => ['nullable', 'boolean'],
            'whose' => ['nullable', 'string', 'regex:/^(shared|[1-9]\d{0,9})$/D'],
        ], [
            'whose.*' => 'Choose whose account it is.',
            'name.required' => 'Give the account a name.',
            'name.max' => 'Keep the name to 100 characters.',
            'opened_on.required' => 'Choose the day of the opening balance.',
            'opened_on.date_format' => 'Choose the day of the opening balance.',
            'last4.regex' => 'Enter only the last four digits. Keep never asks for a full account number.',
            'institution.max' => 'Keep the bank or card company to 100 characters.',
        ]);
    }

    /**
     * What each Whose choice's accounts come to, for those with an account
     * and Shared; the last is Everyone, and the others add up to it.
     *
     * @param  list<BalanceGroup>  $groups  everyone's
     * @param  list<Whose>  $choices
     * @return list<array{whose: Whose, total: Money}>
     */
    private static function totals(array $groups, array $choices): array
    {
        $rows = array_merge(...array_map(static fn (BalanceGroup $g): array => $g->accounts, $groups));
        $totals = [];

        foreach ($choices as $whose) {
            $theirs = array_filter($rows, static fn (array $row): bool => $whose->holds($row['account']));

            if ($theirs !== [] || $whose->key === Whose::SHARED) {
                $totals[] = ['whose' => $whose, 'total' => Money::sum(array_column($theirs, 'balance'))];
            }
        }

        // Everyone is the first choice, and the last figure.
        return [...array_slice($totals, 1), ...array_slice($totals, 0, 1)];
    }

    /**
     * "Whose account is it?": the choices, or none in a household of one.
     *
     * @return list<Whose>
     */
    private static function owners(?Account $account): array
    {
        $list = app(WhoseList::class);

        return $list->offered() ? $list->forAccount($account) : [];
    }

    private static function ownerId(?string $whose): ?int
    {
        return $whose === null || $whose === Whose::SHARED ? null : (int) $whose;
    }

    /**
     * "How sales take lots" on an investment account's edit page (Keep 0.5,
     * step 8): each security it has activity in, its method, whether a sale has
     * fixed it, and whether average cost is offered (funds and ETFs only).
     *
     * @return list<array{security: Security, method: LotMethod, fixed: bool, average: bool}>
     */
    private static function holdingMethods(Account $account): array
    {
        $ids = DB::table('investment_activities')->where('account_id', $account->id)->whereNotNull('security_id')->distinct()->pluck('security_id')->all();

        return Security::query()->whereIn('id', $ids)->orderBy('symbol')->get()->map(static fn (Security $security): array => [
            'security' => $security,
            'method' => HoldingMethods::of($account->id, $security->id),
            'fixed' => HoldingMethods::isFixed($account->id, $security->id),
            'average' => $security->type->allowsAverageCost(),
        ])->all();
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
     * The months an account has transactions in, newest first: "2026-10" =>
     * "October 2026", from one grouped query.
     *
     * @return array<string, string>
     */
    public static function monthsOf(Account $account): array
    {
        $query = Transaction::query()->where('account_id', $account->id);
        $month = 'substr('.$query->getQuery()->getGrammar()->wrap('date').', 1, 7)';
        $months = [];

        foreach ($query->selectRaw($month.' as month_key')->groupByRaw($month)->orderByRaw($month.' desc')->pluck('month_key') as $key) {
            $months[(string) $key] = CarbonImmutable::createFromFormat('!Y-m', (string) $key, 'UTC')->format('F Y');
        }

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

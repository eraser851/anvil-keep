<?php

namespace App\Http\Controllers;

use App\Balances\Balances;
use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\ChoosesWhose;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Category;
use App\Models\Rule;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Rules\RuleService;
use App\Support\DateOnly;
use App\Support\Show;
use App\Taxes\TagService;
use App\Transactions\TransactionList;
use App\Transactions\TransactionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Spending (plan items 8 and 9): the transactions, newest first, filtered by
 * account, category, month and search; a month's money in and out, and the
 * same by category, with transfers left out (mockup question KM1) and refunds
 * lowering their own category (KM17); and categorizing many at once.
 */
class SpendingController extends Controller
{
    use ChoosesWhose;
    use RefusesPlainly;

    /** Transactions per page, as the mockups show them. */
    private const PER_PAGE = 30;

    public function __construct(
        private readonly TransactionList $list,
        private readonly Balances $balances,
        private readonly CategoryService $categories,
    ) {}

    public function index(Request $request): View
    {
        $today = DateOnly::today();
        // Keep 0.7 (H6): whose accounts are counted; the account filter offers those, and no other.
        $choice = $this->whose($request);
        $whose = $choice['whose'];
        $accounts = $whose->accounts(Account::query())->orderBy('name')->get();
        $accountId = self::id($request->query('account'));
        $account = $accountId === null ? null : $accounts->firstWhere('id', $accountId);
        $accountId = $account?->id;

        $uncategorized = $request->boolean('uncategorized') || $request->query('category') === TransactionList::NEEDS_CATEGORY;
        $category = $uncategorized ? TransactionList::NEEDS_CATEGORY : self::id($request->query('category'));

        $months = self::months($accountId);
        $month = AccountController::chosenMonth($request->query('month'), $months, $today);
        [$year, $monthNumber] = $month === null ? [null, null] : array_map('intval', explode('-', $month));

        $search = trim((string) $request->query('q', ''));
        $page = max(1, (int) $request->query('page', 1));

        $rule = self::id($request->query('rule')) === null ? null : Rule::query()->find(self::id($request->query('rule')));
        // Keep 0.6: the tax tag filter (a tag, "none" for no tag, or any).
        $tag = $request->query('tag') === TransactionList::NO_TAG ? TransactionList::NO_TAG : self::id($request->query('tag'));
        $found = $this->list->find($year, $monthNumber, $accountId, $category, $search === '' ? null : $search, self::PER_PAGE, ($page - 1) * self::PER_PAGE, $rule?->id, $tag, $whose);

        // A search that finds nothing this month: how many it finds in the other months.
        $elsewhere = $found['total'] === 0 && $search !== '' && $month !== null
            ? $this->list->find(null, null, $accountId, $category, $search, 1, whose: $whose)['total']
            : 0;
        $needs = $this->list->find($year, $monthNumber, $accountId, TransactionList::NEEDS_CATEGORY, $search === '' ? null : $search, 1, whose: $whose)['total'];

        return view('spending.index', [
            'today' => $today,
            'accounts' => $accounts,
            'account' => $account,
            'categories' => $this->categories->choosable(),
            'retired' => Category::query()->with('group')->whereNotNull('retired_at')->orderBy('name')->get(),
            'category' => $category,
            'uncategorized' => $uncategorized,
            'months' => $months,
            'month' => $month,
            'monthLabel' => $month === null ? 'All months' : CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')->format('F Y'),
            'search' => $search,
            'rule' => $rule,
            'tag' => $tag,
            'taxTags' => TaxTag::query()->orderBy('position')->orderBy('id')->get(),
            'elsewhere' => $elsewhere,
            'rows' => $found['rows'],
            'total' => $found['total'],
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'needs' => $needs,
            'needCategory' => $this->balances->needCategory($whose),
            'spending' => $month === null ? null : $this->balances->spendingMonth($year, $monthNumber, $account, $whose),
        ] + $choice);
    }

    /** Give the ticked transactions one category (plan item 8), and a payee or a memo (Keep 0.3, WM24). */
    public function categorize(Request $request, TransactionService $transactions): RedirectResponse
    {
        $back = self::back($request->input('back'));
        $picked = array_values(array_unique(array_map('intval', array_filter((array) $request->input('picked', []), static fn (mixed $id): bool => is_scalar($id) && ctype_digit((string) $id)))));

        if ($picked === []) {
            return redirect()->to($back)->withInput()->withErrors(['picked' => 'Tick the transactions to give a category to, then choose it.']);
        }

        $categoryId = self::id($request->input('category'));
        // Keep 0.3 (WM24): a payee and a memo too; an empty field changes nothing.
        $payee = trim((string) (is_scalar($request->input('payee')) ? $request->input('payee') : ''));
        $memo = trim((string) (is_scalar($request->input('memo')) ? $request->input('memo') : ''));

        // Keep 0.6: "Tag" adds or removes one tax tag on every ticked transaction, set by you.
        $tagId = self::id($request->input('tax_tag'));
        $tag = $tagId === null ? null : TaxTag::query()->find($tagId);
        $addTag = $request->input('tag_do', 'add') !== 'remove';

        if ($categoryId === null && $payee === '' && $memo === '' && $tag === null) {
            return redirect()->to($back)->withInput()->withErrors(['picked' => 'Choose a category or a tag, or type a payee or a memo, to set on the ticked ones.']);
        }

        if ($categoryId === null && $payee === '' && $memo === '' && $tag !== null) {
            return $this->orBack(function () use ($picked, $tag, $addTag, $back): RedirectResponse {
                $result = app(TagService::class)->bulk($picked, $tag, $addTag);
                $left = [];

                if ($result['split'] > 0) {
                    $left[] = Show::count($result['split'], 'split transaction').' skipped: tag its lines on its page.';
                }

                if ($result['transfer'] > 0) {
                    $left[] = Show::count($result['transfer'], 'transfer').' skipped: a transfer takes no tag.';
                }

                return redirect()->to($back)
                    ->with('status', $result['changed'] === 0
                        ? ($addTag ? 'They already had '.$tag->name.'.' : 'None of them had '.$tag->name.'.')
                        : ($addTag ? 'Added ' : 'Removed ').$tag->name.($addTag ? ' to ' : ' from ').Show::count($result['changed'], 'transaction').', set by you.')
                    ->with('status_detail', $left === [] ? null : implode(' ', $left));
            });
        }

        return $this->orBack(function () use ($transactions, $picked, $categoryId, $payee, $memo, $back, $tag, $addTag): RedirectResponse {
            $before = Transaction::query()->whereKey($picked)->get(['id', 'category_id', 'payee', 'memo'])->keyBy('id');
            $result = $categoryId === null ? ['changed' => 0, 'transfers' => 0, 'split' => 0, 'trade_legs' => 0] : $transactions->categorize($picked, $categoryId);
            $transactions->setPayeeAndMemo($picked, $payee === '' ? null : $payee, $memo === '' ? null : $memo);
            $tagged = $tag === null ? null : app(TagService::class)->bulk($picked, $tag, $addTag);
            $changed = Transaction::query()->whereKey($picked)->get(['id', 'category_id', 'payee', 'memo'])
                ->filter(fn (Transaction $t): bool => $t->category_id !== $before[$t->id]->category_id || $t->payee !== $before[$t->id]->payee || $t->memo !== $before[$t->id]->memo)
                ->count();
            $label = $categoryId === null ? null : Category::query()->with('group')->findOrFail($categoryId)->label();
            $what = Show::list(array_values(array_filter([$label, $payee === '' ? null : 'the payee', $memo === '' ? null : 'the memo'])));
            $left = [];

            if ($result['transfers'] > 0) {
                $left[] = Show::count($result['transfers'], 'transfer').' left as '.($result['transfers'] === 1 ? 'it was' : 'they were').': a transfer takes no category.';
            }

            if ($result['split'] > 0) {
                $left[] = Show::count($result['split'], 'split transaction').' left as '.($result['split'] === 1 ? 'it was' : 'they were').': each line has its own category.';
            }

            if ($result['trade_legs'] > 0) {
                $left[] = Show::count($result['trade_legs'], 'investment leg').' left as '.($result['trade_legs'] === 1 ? 'it was' : 'they were').': the cash of a buy or a sale takes no category.';
            }

            if ($tagged !== null) {
                $left[] = ($addTag ? 'Added ' : 'Removed ').$tag->name.($addTag ? ' to ' : ' from ').Show::count($tagged['changed'], 'transaction')
                    .($tagged['split'] + $tagged['transfer'] > 0 ? '; '.Show::count($tagged['split'] + $tagged['transfer'], 'was', 'were').' skipped (a split transaction is tagged on its lines, a transfer takes no tag)' : '').'.';
            }

            // One payee among the ticked ones: offer a rule for the rest (V6).
            $tidy = Transaction::query()->whereKey($picked)->whereNotNull('bank_text')->whereNull('transfer_peer_id')->get()
                ->groupBy(fn (Transaction $t): string => app(RuleService::class)->tidyOf((string) $t->bank_text));

            return redirect()->to($back)
                ->with('status', $changed === 0 ? 'They already had '.($label ?? 'what you chose').'.' : 'Set '.$what.' on '.Show::count($changed, 'transaction').'.')
                ->with('status_detail', $left === [] ? null : implode(' ', $left))
                ->with('rule_offer', $result['changed'] > 0 && $tidy->count() === 1 ? ['transaction' => $tidy->first()->first()->id, 'payee' => false, 'category' => true] : null);
        });
    }

    /**
     * The months that have transactions in the accounts the list shows, newest
     * first: "2026-10" => "October 2026".
     *
     * @return array<string, string>
     */
    private static function months(?int $accountId): array
    {
        // One grouped query, not every date (Keep 0.3, W5).
        $query = Transaction::query()->when($accountId !== null, fn ($q) => $q->where('account_id', $accountId));
        $month = 'substr('.$query->getQuery()->getGrammar()->wrap('date').', 1, 7)';
        $months = [];

        foreach ($query->selectRaw($month.' as month_key')->groupByRaw($month)->orderByRaw($month.' desc')->pluck('month_key') as $key) {
            $months[(string) $key] = CarbonImmutable::createFromFormat('!Y-m', (string) $key, 'UTC')->format('F Y');
        }

        return $months;
    }

    private static function id(mixed $value): ?int
    {
        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Where to go back to after categorizing: an address of this site only. */
    private static function back(mixed $value): string
    {
        $value = is_string($value) ? $value : '';
        $base = url('/');

        return $value !== '' && (Str::startsWith($value, $base.'/') || $value === $base) ? $value : route('spending');
    }
}

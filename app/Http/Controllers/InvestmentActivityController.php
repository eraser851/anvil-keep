<?php

namespace App\Http\Controllers;

use App\Accounts\AccountKind;
use App\Categories\CategoryService;
use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Invest\ActivityForm;
use App\Invest\ActivityKind;
use App\Invest\ActivityPreview;
use App\Invest\ActivityService;
use App\Invest\DisplayOrder;
use App\Invest\HoldingMethods;
use App\Invest\LotMethod;
use App\Invest\Lots;
use App\Invest\Securities;
use App\Models\Account;
use App\Models\Category;
use App\Models\Security;
use App\Money\AmountException;
use App\Money\Money;
use App\Money\Quantity;
use App\Support\DateOnly;
use App\Support\Saving;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Plan › Investments › Activity (Keep 0.5, plan step 8, mockups YM9 to YM25,
 * YM44 to YM49): the list of investment activity, the form for every kind
 * (the kind first, then only its fields, with a preview of what it makes),
 * changing and removing an activity, and choosing a sale's lots.
 *
 * Everything is written through App\Invest\ActivityService, never around it.
 * The preview is the same change made and undone (App\Invest\ActivityPreview).
 * A change that would alter or remove a cash row ticked on a finished
 * reconciliation asks first, as a transaction's edit does (Keep 0.3, WM7),
 * and then marks that statement "Changed since".
 */
class InvestmentActivityController extends Controller
{
    use RefusesPlainly;

    public const PER_PAGE = 100;

    public function __construct(
        private readonly ActivityService $activities,
        private readonly ActivityPreview $preview,
        private readonly Securities $securities,
        private readonly CategoryService $categories,
    ) {}

    public function index(Request $request): View
    {
        $accounts = self::investmentAccounts();
        $account = ctype_digit((string) $request->query('account')) ? (int) $request->query('account') : null;
        $security = ctype_digit((string) $request->query('security')) ? (int) $request->query('security') : null;
        $show = in_array($request->query('show'), ActivityForm::KINDS, true) ? (string) $request->query('show') : null;

        $query = DB::table('investment_activities')
            ->when($account !== null, fn ($q) => $q->where('account_id', $account))
            ->when($security !== null, fn ($q) => $q->where(fn ($q) => $q->where('security_id', $security)->orWhere('other_security_id', $security)))
            ->when($show !== null, fn ($q) => $show === 'transfer' ? $q->whereIn('kind', [ActivityKind::TransferOut->value, ActivityKind::TransferIn->value]) : $q->where('kind', $show));

        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $query)->count();
        $rows = (clone $query)->orderBy('date')->orderBy('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        return view('investments.activity.index', [
            'rows' => self::listRows($rows),
            'accounts' => $accounts,
            'securities' => DisplayOrder::securities(Security::query()->get()),
            'filters' => ['account' => $account, 'security' => $security, 'show' => $show],
            'page' => $page,
            'more' => $total > $page * self::PER_PAGE,
            'total' => $total,
        ]);
    }

    /** Step 1: what happened. */
    public function create(Request $request): View|RedirectResponse
    {
        $kind = (string) $request->query('kind', '');

        if (in_array($kind, ActivityForm::KINDS, true)) {
            return redirect()->route('plan.investments.activity.form', array_filter(['kind' => $kind, 'account' => $request->query('account')]));
        }

        return view('investments.activity.kind', [
            'kinds' => ActivityForm::KINDS,
            'account' => $request->query('account'),
            'hasAccounts' => self::investmentAccounts()->isNotEmpty(),
        ]);
    }

    /** Step 2: the kind's own fields. */
    public function form(Request $request, string $kind): View|RedirectResponse
    {
        if (! in_array($kind, ActivityForm::KINDS, true)) {
            return redirect()->route('plan.investments.activity.create');
        }

        $values = [
            'account' => (string) $request->query('account', ''),
            'date' => DateOnly::today()->format('Y-m-d'),
            'security' => (string) $request->query('security', ''),
        ];

        return $this->page($kind, $values, null);
    }

    public function store(Request $request, string $kind): RedirectResponse
    {
        if (! in_array($kind, ActivityForm::KINDS, true)) {
            return redirect()->route('plan.investments.activity.create');
        }

        $back = redirect()->route('plan.investments.activity.form', ['kind' => $kind]);

        return $this->save($request, $kind, null, $back);
    }

    public function edit(Request $request, int $activity): View
    {
        $row = self::find($activity);
        $kind = ActivityForm::kindOf(ActivityKind::from((string) $row->kind));
        $values = ActivityForm::valuesOf($activity);

        $picks = DB::table('lot_picks')->where('sale_activity_id', $activity)->get();
        if ($picks->isNotEmpty()) {
            $values['lots'] = 'chosen';
            $values['pick'] = $picks->mapWithKeys(fn (object $p): array => [(int) $p->origin_activity_id => (string) $p->quantity])->all();
        }

        return $this->page($kind, $values, $row);
    }

    public function update(Request $request, int $activity): RedirectResponse
    {
        $row = self::find($activity);
        $kind = ActivityForm::kindOf(ActivityKind::from((string) $row->kind));

        return $this->save($request, $kind, $row, redirect()->route('plan.investments.activity.edit', $activity));
    }

    public function confirmDelete(int $activity): View
    {
        $row = self::find($activity);
        $ids = array_values(array_filter([(int) $row->id, $row->peer_activity_id === null ? null : (int) $row->peer_activity_id]));
        $check = $this->preview->run(function () use ($activity): array {
            $this->activities->remove($activity);

            return [];
        });

        return view('investments.activity.delete', [
            'row' => self::listRows(collect([$row]))[0],
            'activity' => $row,
            'reconciled' => ActivityPreview::reconciledOnRemove($ids),
            'refusal' => $check['error'],
            'peer' => $row->peer_activity_id === null ? null : self::listRows(DB::table('investment_activities')->where('id', $row->peer_activity_id)->get())[0],
        ]);
    }

    public function destroy(Request $request, int $activity): RedirectResponse
    {
        $row = self::find($activity);
        $ids = array_values(array_filter([(int) $row->id, $row->peer_activity_id === null ? null : (int) $row->peer_activity_id]));

        // An activity with cash on a finished statement is removed only from the page that asked first.
        $asks = static fn (): bool => ! $request->boolean('reconciled_ok') && ActivityPreview::reconciledOnRemove($ids) !== [];

        if ($asks()) {
            return redirect()->route('plan.investments.activity.delete', $activity);
        }

        $what = ActivityForm::title(ActivityForm::kindOf(ActivityKind::from((string) $row->kind)));

        return $this->orBack(function () use ($activity, $what, $asks): RedirectResponse {
            $removed = Saving::run(function () use ($activity, $asks): bool {
                // Asked again once it is this save's turn: its statement may just have been finished.
                if ($asks()) {
                    return false;
                }

                $this->activities->remove($activity);

                return true;
            });

            if (! $removed) {
                return redirect()->route('plan.investments.activity.delete', $activity);
            }

            return redirect()->route('plan.investments.activity')->with('status', "{$what} removed.")
                ->with('status_detail', 'Its cash went with it, and the lots were worked out again. The change history keeps a record of it.');
        });
    }

    /** A stored sale's lots: choose them, or go back to first in, first out (mockups YM44, YM45). */
    public function lots(int $activity): View|RedirectResponse
    {
        $row = self::find($activity);

        if (ActivityKind::from((string) $row->kind) !== ActivityKind::Sell) {
            return redirect()->route('plan.investments.activity.edit', $activity);
        }

        $security = Security::query()->findOrFail($row->security_id);
        $account = Account::query()->findOrFail($row->account_id);
        $before = $this->preview->lotsBefore($account->id, $security, substr((string) $row->date, 0, 10), ActivityKind::Sell, $activity);
        $picks = DB::table('lot_picks')->where('sale_activity_id', $activity)->pluck('quantity', 'origin_activity_id')->all();

        if ($picks === []) {
            // What first in, first out takes now, as the starting point.
            $picks = DB::table('sale_pieces')->where('sale_activity_id', $activity)->pluck('quantity', 'origin_activity_id')->all();
        }

        $net = Money::ofMinor((int) $row->amount_minor - (int) $row->fee_minor);

        return view('investments.activity.lots', [
            'activity' => $row,
            'account' => $account,
            'security' => $security,
            'symbol' => Securities::symbolOn($security->id, substr((string) $row->date, 0, 10)),
            'lots' => $before['lots'],
            'picks' => $picks,
            'net' => $net,
            'chosen' => DB::table('lot_picks')->where('sale_activity_id', $activity)->exists(),
            'method' => HoldingMethods::of($account->id, $security->id),
            'preview' => session('activity_preview'),
        ]);
    }

    public function saveLots(Request $request, int $activity): RedirectResponse
    {
        $row = self::find($activity);
        $security = Security::query()->findOrFail($row->security_id);
        $back = redirect()->route('plan.investments.activity.lots', $activity);

        if ($request->input('action') === 'fifo') {
            return $this->orBack(function () use ($activity): RedirectResponse {
                $this->activities->change($activity, [], []);

                return redirect()->route('plan.investments.activity')->with('status', 'The sale takes its lots first in, first out.')
                    ->with('status_detail', 'Its sale pieces were worked out again.');
            }, 'picks');
        }

        $picks = [];
        $sum = Quantity::zero($security->scale);

        foreach ((array) $request->input('pick', []) as $origin => $typed) {
            $text = str_replace([',', ' '], '', trim((string) $typed));

            if ($text === '') {
                continue;
            }

            try {
                $quantity = Quantity::of($text, $security->scale);
            } catch (AmountException $e) {
                return $back->withInput()->withErrors(['picks' => $e->getMessage()]);
            }

            if ($quantity->isNegative()) {
                return $back->withInput()->withErrors(['picks' => 'Enter what you sell from each lot as zero or more.']);
            }

            if ($quantity->isPositive()) {
                $picks[] = ['origin' => (int) $origin, 'quantity' => $quantity->toPlainString()];
                $sum = $sum->plus($quantity);
            }
        }

        $sold = Quantity::of((string) $row->quantity, $security->scale);

        if (! $sum->equals($sold)) {
            return $back->withInput()->withErrors(['picks' => sprintf('The chosen lots add up to %s. The sale is %s.', $sum, $sold)]);
        }

        if ($request->input('action') === 'preview') {
            $preview = $this->preview->run(function () use ($activity, $picks): int {
                $this->activities->change($activity, [], $picks);

                return $activity;
            }, [$activity]);

            return $back->withInput()->with('activity_preview', $preview)->withErrors($preview['error'] === null ? [] : ['picks' => $preview['error']]);
        }

        return $this->orBack(function () use ($activity, $picks): RedirectResponse {
            $this->activities->change($activity, [], $picks);

            return redirect()->route('plan.investments.activity')->with('status', 'The sale uses the lots you chose.')
                ->with('status_detail', 'Its sale pieces were worked out again. Named lots decide a sale whatever the holding\'s method.');
        }, 'picks');
    }

    // ---------------------------------------------------------------------

    /**
     * Preview or save a new activity ($row null) or a change to one.
     */
    private function save(Request $request, string $kind, ?object $row, RedirectResponse $back): RedirectResponse
    {
        $action = (string) $request->input('action', 'save');

        // "Choose the lots instead" and "Use first in, first out": the form again, the lots asked for or not.
        if (in_array($action, ['choose', 'fifo'], true)) {
            return $back->withInput(['lots' => $action === 'choose' ? 'chosen' : 'fifo'] + $request->except(['_token', '_method', 'action', 'lots']));
        }

        $form = ActivityForm::read($kind, $request->all());

        if (! $form->isValid()) {
            return $back->withInput()->withErrors($form->errors);
        }

        $id = $row === null ? null : (int) $row->id;

        // Taking more than is held, said under the quantity in the account's own words (mockup YM15).
        $takes = $form->kind === 'transfer' ? $form->transfer['out'] : $form->fields;
        if (in_array($form->kind, ['sell', 'cash_in_lieu', 'transfer', 'trade'], true) && $form->account !== null && $form->security !== null) {
            $held = $this->preview->lotsBefore($form->account->id, $form->security, (string) $takes['date'], $form->kind === 'transfer' ? ActivityKind::TransferOut : ActivityKind::from($form->kind), $id);
            $wanted = Quantity::of((string) $takes['quantity'], $form->security->scale);
            $have = Quantity::of($held['held'], $form->security->scale);

            if ($wanted->compareTo($have) > 0) {
                return $back->withInput()->withErrors(['quantity' => sprintf(
                    '%s holds %s %s on %s. %s can\'t be more than that.',
                    $form->account->name,
                    $have,
                    Securities::symbolOn($form->security->id, (string) $takes['date']),
                    Show::shortDay((string) $takes['date']),
                    match ($form->kind) {
                        'sell' => 'A sale',
                        'cash_in_lieu' => 'Cash in lieu',
                        'transfer' => 'A transfer',
                        default => 'A trade',
                    },
                )]);
            }
        }
        $existing = $row === null ? [] : array_values(array_filter([$id, $row->peer_activity_id === null ? null : (int) $row->peer_activity_id]));
        $write = $this->writer($form, $id);
        $preview = $this->preview->run($write, $existing);

        if ($action === 'preview') {
            return $back->withInput()->with('activity_preview', $preview)->withErrors($preview['error'] === null ? [] : ['form' => $preview['error']]);
        }

        if ($preview['error'] !== null) {
            return $back->withInput()->withErrors(['form' => $preview['error']]);
        }

        $ask = static fn (array $reconciled): RedirectResponse => $back->withInput($request->except(['_token', '_method', 'reconciled_ok']))
            ->with('reconciled_ask', $reconciled)->with('activity_preview', ['reconciled' => $reconciled] + $preview);

        if ($preview['reconciled'] !== [] && ! $request->boolean('reconciled_ok')) {
            return $ask($preview['reconciled']);
        }

        return $this->orBack(function () use ($request, $write, $existing, $ask, $form, $row): RedirectResponse {
            $reconciled = $this->preview->save($write, $existing, $request->boolean('reconciled_ok'));

            if ($reconciled !== []) {
                return $ask($reconciled);
            }

            $title = ActivityForm::title($form->kind);
            $status = $row === null ? "{$title} added." : "{$title} saved.";
            $detail = match (true) {
                $form->kind === 'symbol_change' => 'Earlier activity still shows under the symbol it had on its date.',
                $form->kind === 'transfer' => 'Both halves were saved; the lots moved with their dates and basis.',
                default => 'Its cash and the lots were worked out from it.',
            };

            return redirect()->route('plan.investments.activity', array_filter(['account' => $form->account?->id]))->with('status', $status)->with('status_detail', $detail);
        });
    }

    /** The change through ActivityService, giving the activities' ids. */
    private function writer(ActivityForm $form, ?int $id): \Closure
    {
        $service = $this->activities;

        if ($form->kind === 'transfer') {
            return $id === null
                ? static fn (): array => $service->addTransfer($form->transfer['out'], $form->transfer['in'])
                : static function () use ($service, $form, $id): array {
                    $service->changeTransfer($id, $form->transfer['out'], $form->transfer['in']);

                    return [$id];
                };
        }

        // A sale's chosen lots: the ones typed, or none (first in, first out). Other kinds leave picks alone.
        $picks = $form->kind === 'sell' ? ($form->choosing ? $form->picks : []) : null;

        if ($id === null) {
            return static fn (): int => $service->add($form->fields, $picks === [] ? null : $picks, $form->category);
        }

        $fields = $form->fields;
        unset($fields['kind']);

        return static function () use ($service, $id, $fields, $picks, $form): int {
            $service->change($id, $fields, $picks, $form->category);

            return $id;
        };
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function page(string $kind, array $values, ?object $row): View
    {
        $old = session()->getOldInput();
        $current = $old === [] ? $values : array_merge($values, $old);
        $accounts = self::investmentAccounts($row === null ? null : (int) $row->account_id);
        $security = ctype_digit((string) ($current['security'] ?? '')) ? Security::query()->find((int) $current['security']) : null;
        $account = ctype_digit((string) ($current['account'] ?? '')) ? Account::query()->find((int) $current['account']) : null;
        $date = (string) ($current['date'] ?? '');
        $held = null;
        $method = null;

        // A sale (and the other kinds that take from lots): what is held just before it, and its lots to choose from.
        if ($security !== null && $account !== null && $account->kind->isInvestment() && self::isDay($date) && in_array($kind, ['sell', 'cash_in_lieu', 'transfer', 'trade'], true)) {
            $held = $this->preview->lotsBefore($account->id, $security, DateOnly::text($date), $kind === 'sell' ? ActivityKind::Sell : ActivityKind::from($kind === 'transfer' ? 'transfer_out' : $kind), $row === null ? null : (int) $row->id);
            $method = HoldingMethods::of($account->id, $security->id);
        }

        $lots = $current['lots'] ?? ($method === LotMethod::Chosen ? 'chosen' : 'fifo');

        return view('investments.activity.form', [
            'kind' => $kind,
            'title' => ActivityForm::title($kind),
            'lead' => ActivityForm::lead($kind),
            'values' => $values,
            'current' => $current,
            'activity' => $row,
            'accounts' => $accounts,
            'securities' => $this->securities->choosable($row?->security_id === null ? null : (int) $row->security_id),
            'categories' => $kind === 'fee' ? $this->categories->choosable() : collect(),
            'security' => $security,
            'account' => $account,
            'held' => $held,
            'method' => $method,
            'choosing' => $kind === 'sell' && $lots === 'chosen' && $held !== null,
            'preview' => session('activity_preview'),
            'reconciledAsk' => session('reconciled_ask'),
            'history' => $row === null ? [] : Describe::entries(History::of('investment_activity', (int) $row->id)),
        ]);
    }

    /** @return Collection<int, Account> */
    private static function investmentAccounts(?int $including = null)
    {
        return DisplayOrder::accounts(Account::query()
            ->whereIn('kind', array_map(static fn ($kind): string => $kind->value, AccountKind::investment()))
            ->where(fn ($q) => $q->whereNull('archived_at')->when($including !== null, fn ($q) => $q->orWhere('id', $including)))
            ->get());
    }

    private static function isDay(string $date): bool
    {
        try {
            DateOnly::parse($date);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private static function find(int $id): object
    {
        $row = DB::table('investment_activities')->where('id', $id)->first();

        abort_if($row === null, 404);

        return $row;
    }

    /**
     * The list's rows, as the mockup's Activity table (YM46): the date, the
     * kind, the symbol on its date, the quantity, the cash rows it made and
     * what it does to the lots.
     *
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    public static function listRows($rows): array
    {
        $ids = $rows->pluck('id')->all();
        $own = $rows->pluck('transaction_id')->filter()->all();
        $cash = [];
        $categories = [];

        foreach (DB::table('transactions')->where(fn ($q) => $q->whereIn('investment_activity_id', $ids)->orWhereIn('id', $own))->orderBy('id')->get(['id', 'amount_minor', 'investment_activity_id', 'category_id']) as $t) {
            $activity = $t->investment_activity_id ?? $rows->firstWhere('transaction_id', $t->id)?->id;
            $cash[$activity][] = Money::ofMinor((int) $t->amount_minor);

            if ($t->investment_activity_id === null && $t->category_id !== null) {
                $categories[$activity] = Category::query()->with('group')->find($t->category_id)?->label();
            }
        }

        $pieces = [];
        foreach (DB::table('sale_pieces')->whereIn('sale_activity_id', $ids)->orderBy('acquired_on')->orderBy('id')->get() as $piece) {
            $pieces[$piece->sale_activity_id][] = $piece;
        }

        $made = DB::table('lots')->whereIn('origin_activity_id', $ids)->whereNotNull('basis_original_minor')->pluck('basis_original_minor', 'origin_activity_id')->all();
        $chosen = DB::table('lot_picks')->whereIn('sale_activity_id', $ids)->distinct()->pluck('sale_activity_id')->map(static fn ($id): int => (int) $id)->all();
        $accounts = Account::query()->pluck('name', 'id')->all();
        $scales = DB::table('securities')->pluck('scale', 'id')->all();
        $money = static fn (mixed $minor): string => Money::ofMinor((int) $minor)->format();
        // What a split dropped below the security's decimal places (plan section D, decision
        // (iiii)): only a split with an old side above 1 can drop anything, so the replay is
        // made only when such a split is listed.
        $dropped = $rows->contains(static fn (object $r): bool => $r->kind === ActivityKind::Split->value && (int) $r->ratio_old > 1)
            ? app(Lots::class)->droppedBySplit()
            : [];
        $piecesWords = static function (array $list): string {
            $parts = array_map(static fn (object $p): string => ($p->term === 'long' ? 'long ' : 'short ').($p->basis_minor === null ? 'basis missing' : Money::ofMinor((int) $p->proceeds_minor - (int) $p->basis_minor)->formatSigned()), $list);

            return Show::count(count($list), 'piece').($parts === [] ? '' : ': '.implode(', ', $parts));
        };
        $list = [];

        foreach ($rows as $row) {
            $kind = ActivityKind::from((string) $row->kind);
            $date = substr((string) $row->date, 0, 10);
            // A symbol change shows the symbol it replaced (mockup YM46); every other row the symbol on its date.
            $symbol = $kind === ActivityKind::SymbolChange ? (string) $row->old_symbol : ($row->security_id === null ? null : Securities::symbolOn((int) $row->security_id, $date));
            $other = $row->other_security_id === null ? null : Securities::symbolOn((int) $row->other_security_id, $date);
            $qty = $row->quantity === null ? null : (string) $row->quantity;
            $its = $pieces[$row->id] ?? [];
            $ratio = sprintf('%d:%d', (int) $row->ratio_new, (int) $row->ratio_old);

            $lots = match ($kind) {
                ActivityKind::Opening => $row->basis_unknown ? 'Basis unknown' : 'Basis '.$money($row->basis_minor),
                ActivityKind::Buy => 'A new lot, basis '.$money($made[$row->id] ?? (int) $row->amount_minor + (int) $row->fee_minor),
                ActivityKind::ReinvestedDividend => 'A new lot, basis the amount',
                ActivityKind::Received => 'A new lot, basis its value, '.$money($row->amount_minor),
                ActivityKind::Sell => $piecesWords($its).(in_array((int) $row->id, $chosen, true) ? '; chosen lots' : ''),
                ActivityKind::CashInLieu => 'A sale of the fraction: '.$piecesWords($its),
                ActivityKind::Trade => sprintf('%s; a new lot of %s %s', $piecesWords($its), $row->other_quantity, $other),
                ActivityKind::Split => (int) $row->ratio_new >= (int) $row->ratio_old ? $ratio.': every open lot × '.rtrim(rtrim(number_format((int) $row->ratio_new / max(1, (int) $row->ratio_old), 6, '.', ''), '0'), '.') : $ratio.', a reverse split: every open lot ÷ '.rtrim(rtrim(number_format((int) $row->ratio_old / max(1, (int) $row->ratio_new), 6, '.', ''), '0'), '.'),
                ActivityKind::SymbolChange => sprintf('%s becomes %s%s: lots untouched', $row->old_symbol, $row->new_symbol, $row->new_name === null ? '' : ', '.$row->new_name),
                ActivityKind::TransferOut => sprintf('Lots move to %s with their dates and basis', $accounts[$row->other_account_id] ?? 'another account').($row->fee_quantity !== null ? sprintf('; the network fee of %s is a small sale', $row->fee_quantity) : ''),
                ActivityKind::TransferIn => sprintf('Lots arrive from %s with their dates and basis', $accounts[$row->other_account_id] ?? 'another account'),
                ActivityKind::Dividend => 'Income › Dividends',
                ActivityKind::Interest => 'Income › Interest',
                ActivityKind::Fee => ($categories[$row->id] ?? 'Needs a category').': spending',
            };

            if ($kind === ActivityKind::Split && isset($dropped[(int) $row->id])) {
                $lots .= sprintf('; a fraction of %s %s was dropped (record any cash in lieu)', Quantity::fractionText($dropped[(int) $row->id]), $symbol);
            }

            $list[] = [
                'id' => (int) $row->id,
                'edit_id' => $kind === ActivityKind::TransferIn && $row->peer_activity_id !== null ? (int) $row->peer_activity_id : (int) $row->id,
                'date' => $date,
                'kind' => $kind,
                'label' => $kind === ActivityKind::TransferOut ? 'Transfer out' : ($kind === ActivityKind::TransferIn ? 'Transfer in' : $kind->label()),
                'account' => $accounts[$row->account_id] ?? '',
                'symbol' => $symbol,
                'quantity' => $qty,
                'cash' => $cash[$row->id] ?? [],
                'lots' => $lots,
                'sell' => $kind === ActivityKind::Sell,
                'memo' => $row->memo,
            ];
        }

        return $list;
    }
}

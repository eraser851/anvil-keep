<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\Balances\Lines;
use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Category;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Models\User;
use App\Money\AmountEntry;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Recurring\RecurringService;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\Saving;
use App\Taxes\TagPurpose;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\TransactionService;
use App\Vault\VaultKeys;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A transaction (plan item 5, plan decision K4): adding one by hand, editing
 * it (categorizing one at a time is part of this), and deleting it after a
 * confirm that says what the balance becomes and what happens if the same row
 * is imported again (mockup question KM15). Every change is kept in the
 * activity history, which the edit page shows.
 *
 * An amount is a "Money out" or "Money in" choice and a positive amount; a
 * typed minus sign also means money out (KM14). It is stored signed.
 *
 * Keep 0.2: a transaction can be split into lines on its own page (plan
 * decision V4); changing a split transaction's amount goes to the rebalance
 * step (SplitController). After you rename a payee or choose a category by
 * hand, Keep offers a rule (V6, VM12): nothing becomes one until you say so.
 */
class TransactionController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly TransactionService $transactions,
        private readonly CategoryService $categories,
    ) {}

    public function create(Request $request): View
    {
        $accounts = Account::query()->active()->orderBy('name')->get();

        return view('transactions.create', [
            'accounts' => $accounts,
            'categories' => $this->categories->choosable(),
            'values' => [
                'account' => old('account', $request->query('account', $accounts->first()?->id)),
                'date' => old('date', Clock::date()),
                'direction' => old('direction', AmountEntry::OUT),
                'amount' => old('amount', ''),
                'payee' => old('payee', ''),
                'category' => old('category', ''),
                'memo' => old('memo', ''),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        try {
            $amount = AmountEntry::read($data['direction'], (string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($request, $data, $amount): RedirectResponse {
            $account = Account::query()->findOrFail($data['account']);
            $transaction = $this->transactions->add(
                $account,
                $data['date'],
                $amount,
                (string) $data['payee'],
                isset($data['category']) ? (int) $data['category'] : null,
                $data['memo'] ?? null,
            );

            $status = "Added {$transaction->payee}: {$transaction->amount()->formatSigned()} in {$account->name}.";
            app(RecurringService::class)->refreshAll(DateOnly::today());

            if ($request->boolean('again')) {
                return redirect()->route('transactions.create', ['account' => $account->id])->with('status', $status);
            }

            return redirect()->route('accounts.show', $account)->with('status', $status);
        });
    }

    public function edit(Request $request, Transaction $transaction): View
    {
        return $this->page($request, $transaction, false);
    }

    /** The same page, with the category made two lines to split it into (V4). */
    public function split(Request $request, Transaction $transaction): View|RedirectResponse
    {
        if ($transaction->isTransfer()) {
            return redirect()->route('transactions.edit', $transaction)->withErrors(['form' => 'A transfer between your accounts can\'t be split: it takes no category.']);
        }

        return $this->page($request, $transaction, true);
    }

    private function page(Request $request, Transaction $transaction, bool $splitting): View
    {
        $transaction->load(['account', 'category.group', 'peer.account', 'import', 'splits.category.group', 'attachments']);
        $amount = $transaction->amount();
        $split = $transaction->splits->isNotEmpty();
        $rows = [];

        if ($split || $splitting) {
            $lines = $transaction->splits->map(fn ($l): array => ['category' => $l->category_id, 'amount' => abs($l->amount_minor) * ($l->amount()->isNegative() === $amount->isNegative() ? 1 : -1), 'memo' => (string) $l->memo])->all();

            if ($lines === []) {
                $lines = [['category' => $transaction->category_id, 'amount' => $amount->abs()->minor(), 'memo' => ''], ['category' => null, 'amount' => null, 'memo' => '']];
            }

            $rows = self::splitRows($lines, max(count($lines), (int) $request->query('rows', 0), count((array) old('lines', []))));
        }

        return view('transactions.edit', [
            'transaction' => $transaction,
            // Keep 0.7: a viewer reads the page; everyone else has its form.
            'readOnly' => ! Gate::allows('change-household'),
            'split' => $split,
            'splitting' => $splitting && ! $split,
            'rows' => $rows,
            'effect' => $split ? $this->effect($transaction) : [],
            'accounts' => Account::query()->where(fn ($q) => $q->whereNull('archived_at')->orWhere('id', $transaction->account_id))->orderBy('name')->get(),
            'categories' => $this->categories->choosable(),
            'history' => Describe::entries(History::of('transaction', $transaction->id)),
            // Keep 0.4 (X15): who added each file, and a file refused for its size before anything ran.
            'adders' => User::query()->whereKey($transaction->attachments->pluck('added_by')->filter()->unique())->pluck('name', 'id')->all(),
            'tooLarge' => $request->boolean('too_large'),
            // Keep 0.7: with the documents passphrase on, a file opens only once the vault is unlocked.
            'vaultLocked' => app(VaultKeys::class)->passphraseMark() !== null && ! app(VaultKeys::class)->areUnlocked(),
            'tagging' => $this->tagging($transaction, $splitting && ! $split, $rows),
            'values' => [
                'account' => old('account', $transaction->account_id),
                'date' => old('date', $transaction->date->format('Y-m-d')),
                'direction' => old('direction', $amount->isNegative() ? AmountEntry::OUT : AmountEntry::IN),
                'amount' => old('amount', $amount->abs()->toPlainString()),
                'payee' => old('payee', $transaction->payee),
                'category' => old('category', $transaction->category_id),
                'memo' => old('memo', (string) $transaction->memo),
            ],
        ]);
    }

    public function update(Request $request, Transaction $transaction): RedirectResponse
    {
        // "Add a line" and "Remove": back to the form with what was typed, one line more or less.
        $lineAction = (string) $request->input('line_action', '');

        if ($lineAction !== '') {
            $lines = array_values((array) $request->input('lines', []));

            if (str_starts_with($lineAction, 'remove-')) {
                unset($lines[(int) substr($lineAction, 7)]);
                $lines = array_values($lines);
            }

            $route = $transaction->splits()->exists() ? 'transactions.edit' : 'transactions.split';

            return redirect()->route($route, [$transaction, 'rows' => max(2, count($lines) + ($lineAction === 'add' ? 1 : 0))])
                ->withInput(['lines' => $lines] + $request->except(['lines', 'line_action', '_token', '_method']));
        }

        $data = $this->validated($request);

        try {
            $amount = AmountEntry::read($data['direction'], (string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        // A reconciled transaction asks before its amount, date or account changes (Keep 0.3, WM7).
        if (self::mustAsk($request, $transaction, $data, $amount)) {
            return self::askFirst($request, $transaction);
        }

        $split = $transaction->splits()->exists();
        $lines = null;

        if ($request->has('lines') && ! $transaction->isTransfer()) {
            $lines = self::linesFrom($request, $amount);

            if ($lines instanceof RedirectResponse) {
                return $lines;
            }

            // The amount changed and the lines weren't changed to it: rebalance first (VM11).
            if ($split && ! $amount->equals($transaction->amount()) && ! Money::sum(array_map(fn (SplitLine $l): Money => $l->amount, $lines))->equals($amount)) {
                // The other changes are saved now; the amount waits for the lines.
                return $this->orBack(function () use ($request, $transaction, $data, $amount): RedirectResponse {
                    $saved = Saving::run(function () use ($request, $transaction, $data, $amount): bool {
                        // Asked again once it is this save's turn: its statement may just have been finished.
                        if (self::mustAsk($request, $transaction->refresh(), $data, $amount)) {
                            return false;
                        }

                        $this->transactions->edit($transaction, [
                            'account_id' => (int) $data['account'],
                            'date' => $data['date'],
                            'payee' => (string) $data['payee'],
                            'memo' => $data['memo'] ?? null,
                        ]);

                        return true;
                    });

                    if (! $saved) {
                        return self::askFirst($request, $transaction);
                    }

                    // "Change it anyway" goes with the amount, which is saved on the next page.
                    return redirect()->route('transactions.rebalance', [$transaction, 'amount' => $amount->abs()->toPlainString(), 'direction' => $data['direction']]
                        + ($request->boolean('reconciled_ok') ? ['reconciled_ok' => 1] : []));
                });
            }
        }

        $payeeBefore = $transaction->payee;
        $categoryBefore = $transaction->category_id;

        // Keep 0.6 (Z5): moving the tax year needs a reason, asked for before anything is saved.
        if ($request->filled('tax_year') && trim((string) $request->input('tax_reason', '')) === '' && (int) $request->input('tax_year') !== (int) substr((string) $data['date'], 0, 4)) {
            return back()->withInput()->withErrors(['tax_reason' => 'Say why it counts in '.(int) $request->input('tax_year').': the reason is shown wherever it is counted.']);
        }

        return $this->orBack(function () use ($request, $transaction, $data, $amount, $lines, $split, $payeeBefore, $categoryBefore): RedirectResponse {
            $changes = [
                'account_id' => (int) $data['account'],
                'date' => $data['date'],
                'amount' => $amount,
                'payee' => (string) $data['payee'],
                'memo' => $data['memo'] ?? null,
            ];

            // A transfer takes no category, so its form has none to change; a split one has its lines.
            if ($lines !== null) {
                $changes['splits'] = $lines;

                // Keep 0.6: split for the first time, the lines chosen for each of its tax tags.
                if (! $split && $request->input('tags_for') === 'spread') {
                    $changes['tag_lines'] = array_map(static fn (mixed $p): array => array_values(array_map('intval', (array) $p)), (array) $request->input('tag_lines', []));
                }
            } elseif (! $transaction->isTransfer() && ! $split) {
                $changes['category_id'] = isset($data['category']) ? (int) $data['category'] : null;
            }

            $saved = Saving::run(function () use ($request, $transaction, $data, $amount, $changes): bool {
                // Asked again once it is this save's turn: its statement may just have been finished.
                if (self::mustAsk($request, $transaction->refresh(), $data, $amount)) {
                    return false;
                }

                $batch = History::batch();
                $this->transactions->edit($transaction, $changes, $batch);
                $this->saveTags($request, $transaction->refresh(), $batch);

                return true;
            });

            if (! $saved) {
                return self::askFirst($request, $transaction);
            }

            $transaction->refresh();
            app(RecurringService::class)->refreshAll(DateOnly::today());

            $payeeChanged = $transaction->payee !== $payeeBefore;
            $categoryChanged = $lines === null && $transaction->category_id !== $categoryBefore && $transaction->category_id !== null;
            $status = $lines !== null && ! $split ? 'Split into '.count($lines).' lines.' : 'Saved the changes.';
            $detail = null;

            if ($payeeChanged || $categoryChanged) {
                $category = $transaction->category_id === null ? null : Category::query()->with('group')->find($transaction->category_id);
                $detail = 'The payee is now '.$transaction->payee.($category !== null ? ', in '.$category->label() : '').'.';
            }

            return redirect()->route('transactions.edit', $transaction)
                ->with('status', $status)
                ->with('status_detail', $detail ?? ($lines !== null ? 'Spending, the budget and Home count each line in its own category.' : null))
                ->with('rule_offer', ['transaction' => $transaction->id, 'payee' => $payeeChanged, 'category' => $categoryChanged]);
        });
    }

    /**
     * Whether a change to a reconciled transaction has to be asked about first:
     * its amount, date or account changes, and "Change it anyway" was not chosen.
     *
     * @param  array<string, mixed>  $data
     */
    private static function mustAsk(Request $request, Transaction $transaction, array $data, Money $amount): bool
    {
        return $transaction->isReconciled() && ! $request->boolean('reconciled_ok') && (
            (int) $data['account'] !== $transaction->account_id
            || $data['date'] !== $transaction->date->format('Y-m-d')
            || ! $amount->equals($transaction->amount())
        );
    }

    /** Back to the form with what was typed, which says why it asks and gives both choices. */
    private static function askFirst(Request $request, Transaction $transaction): RedirectResponse
    {
        return redirect()->route('transactions.edit', $transaction)->withInput($request->except(['_token', '_method']))->with('reconciled_ask', true);
    }

    public function confirmDelete(Transaction $transaction): View
    {
        $transaction->load(['account', 'category.group', 'peer.account', 'import', 'splits.category.group']);

        return view('transactions.delete', [
            'transaction' => $transaction,
            'preview' => $this->transactions->deletePreview($transaction),
            'back' => self::back(request()->query('back')),
        ]);
    }

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        $account = $transaction->account;
        $payee = $transaction->payee;
        $back = self::back($request->input('back'));

        // A reconciled transaction is deleted only from the page that asked first (Keep 0.3, WM7).
        $asks = static fn (): bool => $transaction->isReconciled() && ! $request->boolean('reconciled_ok');
        $ask = static fn (): RedirectResponse => redirect()->route('transactions.delete', array_filter([$transaction, 'back' => $back]));

        if ($asks()) {
            return $ask();
        }

        return $this->orBack(function () use ($transaction, $account, $payee, $back, $asks, $ask): RedirectResponse {
            $deleted = Saving::run(function () use ($transaction, $asks): bool {
                // Asked again once it is this save's turn: its statement may just have been finished.
                $transaction->refresh();

                if ($asks()) {
                    return false;
                }

                $this->transactions->delete($transaction);

                return true;
            });

            if (! $deleted) {
                return $ask();
            }

            app(RecurringService::class)->refreshAll(DateOnly::today());

            return redirect()->to($back ?? route('accounts.show', $account))->with('status', "Deleted {$payee}.")
                ->with('status_detail', 'The change history keeps a record of it.');
        });
    }

    /** Where to go after a delete started elsewhere (a reconciliation's help): an address of this site only. */
    private static function back(mixed $value): ?string
    {
        $value = is_string($value) ? $value : '';
        $base = url('/');

        return $value !== '' && str_starts_with($value, $base.'/') ? $value : null;
    }

    /**
     * Rows for the split lines' form: the lines, then empty ones up to the
     * count, with what was typed when the form comes back.
     *
     * @param  list<array{category: int|null, amount: int|null, memo: string}>  $lines  amounts in the transaction's direction
     * @return list<array{category: int|null, amount: string, memo: string}>
     */
    public static function splitRows(array $lines, int $count): array
    {
        $rows = [];

        for ($i = 0; $i < max($count, count($lines)); $i++) {
            $line = $lines[$i] ?? ['category' => null, 'amount' => null, 'memo' => ''];
            $rows[] = [
                'category' => old("lines.{$i}.category", $line['category']),
                'amount' => old("lines.{$i}.amount", $line['amount'] === null ? '' : Money::ofMinor($line['amount'])->toPlainString()),
                'memo' => old("lines.{$i}.memo", $line['memo']),
            ];
        }

        return $rows;
    }

    /**
     * The split lines as the form sends them: typed in the transaction's
     * direction (a purchase's lines as plus amounts), a line the other way
     * as a minus amount. Empty rows are left out.
     *
     * @return list<SplitLine>|RedirectResponse
     */
    public static function linesFrom(Request $request, Money $total): array|RedirectResponse
    {
        $lines = [];

        foreach (array_values((array) $request->input('lines', [])) as $i => $line) {
            $text = trim((string) ($line['amount'] ?? ''));
            $category = isset($line['category']) && ctype_digit((string) $line['category']) ? (int) $line['category'] : null;
            $memo = trim((string) ($line['memo'] ?? ''));

            if ($text === '' && $category === null && $memo === '') {
                continue;
            }

            try {
                $amount = AmountParser::parse($text === '' ? '0' : $text);
            } catch (AmountException $e) {
                return back()->withInput()->withErrors(['form' => 'Line '.($i + 1).': '.$e->getMessage()]);
            }

            $lines[] = new SplitLine($category, $total->isNegative() ? $amount->negated() : $amount, $memo === '' ? null : $memo);
        }

        return $lines;
    }

    /**
     * What a split changes in its month (mockup transaction-split): each line's
     * category, its total now, and what it would be with the whole amount in
     * the largest line's category.
     *
     * @return list<array{category: Category, now: Money, before: Money}>
     */
    private function effect(Transaction $transaction): array
    {
        $sums = app(Lines::class)->month(Month::of($transaction->date));
        $largest = $transaction->splits->sortByDesc(fn ($l): int => abs($l->amount_minor))->first();
        $rows = [];

        foreach ($transaction->splits->whereNotNull('category_id')->unique('category_id') as $line) {
            $category = $line->category;
            $mine = Money::sum($transaction->splits->where('category_id', $category->id)->map(fn ($l): Money => $l->amount())->all());
            $whole = $largest?->category_id === $category->id ? $transaction->amount() : Money::zero();
            $now = $sums->of($category->id);
            $before = $now->minus($mine)->plus($whole);
            $sign = $category->kind === CategoryKind::Out ? -1 : 1;
            $rows[] = ['category' => $category, 'now' => $sign < 0 ? $now->negated() : $now, 'before' => $sign < 0 ? $before->negated() : $before];
        }

        return $rows;
    }

    /**
     * What the page shows of the tax tags (Keep 0.6), or null when it takes
     * none (a transfer, the cash of a buy or a sale).
     *
     * @param  list<array<string, mixed>>  $rows  the split lines being entered
     * @return array<string, mixed>|null
     */
    private function tagging(Transaction $transaction, bool $splitting, array $rows): ?array
    {
        if ($transaction->isTransfer() || $transaction->isTradeLeg()) {
            return null;
        }

        $tags = app(TagService::class);
        $all = $tags->linksOfTransaction($transaction)->load(['tag', 'rule', 'category.group']);
        $usable = $tags->usable();
        $shown = $usable->concat($all->pluck('tag')->filter(fn (TaxTag $t): bool => $t->isRetired()))->unique('id')->sortBy('position')->values();
        $split = $transaction->splits->isNotEmpty();
        $for = $split ? 'lines' : ($splitting ? ($all->isEmpty() ? null : 'spread') : 'whole');

        $facts = $all->map(function (TaxTagLink $l): string {
            $where = $l->line !== null ? ', line '.$l->line->position : '';

            return $l->tag->name.$where.': '.match ($l->set_by) {
                TaxTagLink::BY_RULE => 'the rule “'.($l->rule?->name ?? 'since deleted').'”',
                TaxTagLink::BY_CATEGORY => 'its category, '.($l->category?->label() ?? 'since deleted'),
                default => Gate::allows('change-household') ? 'you' : 'by hand',
            };
        })->all();

        $shared = $split ? TaxTag::query()->whereIn('id', TagService::shared($all->whereNotNull('transaction_split_id'), $transaction->splits->count()))->orderBy('position')->pluck('name')->all() : [];

        return [
            'for' => $for,
            'tags' => $shown,
            'links' => $all->whereNotNull('transaction_id')->values(),
            'lines' => $transaction->splits,
            'lineLinks' => $all->whereNotNull('transaction_split_id')->groupBy('transaction_split_id'),
            'positions' => range(1, max(2, count($rows))),
            'year' => $all->isEmpty() || $splitting ? null : $tags->yearOf($transaction),
            'facts' => $facts,
            'shared' => $shared,
            // Keep 0.6, step 8: the payments recorded from it, and "Record as a payment" for money
            // out tagged as an estimated payment that no payment names yet.
            'payments' => TaxPayment::query()->where('transaction_id', $transaction->id)->orderBy('id')->get(),
            'payable' => $splitting ? [] : $all->filter(fn (TaxTagLink $l): bool => $l->tag->purpose === TagPurpose::EstimatedPayment)
                ->filter(fn (TaxTagLink $l): bool => ($l->line ?? $transaction)->amount()->isNegative())
                ->reject(fn (TaxTagLink $l): bool => TaxPayment::query()->where('transaction_id', $transaction->id)
                    ->when($l->transaction_split_id !== null, fn ($q) => $q->where('transaction_split_id', $l->transaction_split_id), fn ($q) => $q->whereNull('transaction_split_id'))->exists())
                ->map(fn (TaxTagLink $l): array => ['line' => $l->line])->unique(fn (array $r): int => $r['line']?->id ?? 0)->values()->all(),
        ];
    }

    /**
     * The tax tags and tax year chosen on the page, saved after the rest
     * (Keep 0.6). Only the part the page showed: the whole's tags, or each
     * line's, never both.
     */
    private function saveTags(Request $request, Transaction $transaction, string $batch): void
    {
        $tags = app(TagService::class);
        $for = (string) $request->input('tags_for', '');
        $transaction->load('splits');
        $ids = static fn (mixed $list): array => array_values(array_map('intval', array_filter((array) $list, 'is_numeric')));

        if ($for === 'whole' && TagService::canCarry($transaction)) {
            $tags->choose($transaction, $ids($request->input('tax_tags', [])), $batch);
        } elseif ($for === 'lines' && $transaction->splits->isNotEmpty()) {
            $chosen = (array) $request->input('line_tags', []);

            foreach ($transaction->splits as $line) {
                $tags->choose($line, $ids($chosen[$line->position] ?? []), $batch);
            }
        }

        if ($request->filled('tax_year') && $tags->linksOfTransaction($transaction)->isNotEmpty()) {
            $tags->moveYear($transaction, (int) $request->input('tax_year'), (string) $request->input('tax_reason', ''));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'account' => ['required', 'integer', Rule::exists('accounts', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'direction' => ['required', Rule::in([AmountEntry::OUT, AmountEntry::IN])],
            'amount' => ['required', 'string', 'max:40'],
            'payee' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'memo' => ['nullable', 'string', 'max:2000'],
        ], [
            'account.required' => 'Choose the account.',
            'account.exists' => 'Choose one of your accounts.',
            'date.required' => 'Choose the date.',
            'date.date_format' => 'Choose the date.',
            'direction.required' => 'Choose Money out or Money in.',
            'direction.in' => 'Choose Money out or Money in.',
            'amount.required' => 'Enter an amount.',
            'payee.required' => 'Enter a payee: who you paid, or who paid you.',
            'payee.max' => 'Keep the payee to 255 characters.',
            'category.exists' => 'That category no longer exists. Choose another.',
        ]);
    }
}

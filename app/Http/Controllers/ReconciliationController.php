<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Reconcile\ReconciliationService;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reconciling an account against a statement (Keep 0.3, plan decision W6;
 * mockup questions WM1 to WM7): start with the statement's end date and
 * closing balance (a card's typed as the statement prints it, WM1; the last
 * import's balance offered as a link that fills the form, WM2); tick what
 * the statement lists, saved with a button (WM3); see what may be missing
 * (WM4) and type what the statement has that Keep doesn't (WM5); finish at a
 * difference of exactly zero. An unfinished one is kept and resumed (WM6).
 * Every page works without JavaScript.
 */
class ReconciliationController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly ReconciliationService $reconciliations) {}

    public function create(Request $request): View|RedirectResponse
    {
        $accounts = Account::query()->active()->orderBy('name')->get();
        $chosen = $request->query('account', old('account'));
        $account = $accounts->firstWhere('id', is_scalar($chosen) && ctype_digit((string) $chosen) ? (int) $chosen : -1) ?? $accounts->first();

        if ($account === null) {
            return redirect()->route('accounts.index')->withErrors(['form' => 'Add an account first: a statement is reconciled against one of your accounts.']);
        }

        $open = $this->reconciliations->open($account);

        if ($open !== null) {
            return redirect()->route('reconciliations.show', $open);
        }

        $last = $this->reconciliations->lastFinished($account);
        $offer = $this->reconciliations->lastImportBalance($account);

        // The offer fills the form only when you follow its link (WM2).
        $date = $request->query('date');
        $balance = $request->query('balance');

        return view('reconcile.start', [
            'accounts' => $accounts,
            'account' => $account,
            'last' => $last,
            'offer' => $offer,
            'owed' => ReconciliationService::printsOwed($account),
            'values' => [
                'date' => old('date', is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : ''),
                'balance' => old('balance', is_string($balance) && strlen($balance) <= 40 ? $balance : ''),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account' => ['required', 'integer', Rule::exists('accounts', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'balance' => ['required', 'string', 'max:40'],
        ], [
            'account.required' => 'Choose the account.',
            'account.exists' => 'Choose one of your accounts.',
            'date.required' => 'Type the statement\'s end date.',
            'date.date_format' => 'Type the statement\'s end date.',
            'balance.required' => 'Type the statement\'s closing balance.',
        ]);

        $account = Account::query()->findOrFail($data['account']);

        try {
            $typed = AmountParser::parse((string) $data['balance']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['balance' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($account, $data, $typed): RedirectResponse {
            $reconciliation = $this->reconciliations->start($account, $data['date'], ReconciliationService::fromStatement($account, $typed));

            return redirect()->route('reconciliations.show', $reconciliation)
                ->with('status', 'Started reconciling the statement of '.Show::day($reconciliation->statement_date).'.')
                ->with('status_detail', 'Tick what the statement lists, then save your ticks.');
        });
    }

    public function show(Request $request, Reconciliation $reconciliation): View|RedirectResponse
    {
        if ($reconciliation->isFinished()) {
            return redirect()->route('accounts.show', $reconciliation->account_id);
        }

        $rows = $this->reconciliations->rows($reconciliation);
        $figures = $this->reconciliations->figures($reconciliation);
        $help = null;

        if (! $figures->matches()) {
            $help = $this->reconciliations->help($reconciliation);
            $untickedFar = $rows->filter(fn (Transaction $t): bool => $t->reconciliation_id !== $reconciliation->id
                && ! in_array($t->id, array_map(fn (Transaction $n): int => $n->id, $help->untickedNearTheDate), true));

            // The help shows by itself once everything else is ticked; before that, on asking.
            $showHelp = $request->boolean('help') || ($figures->tickedCount > 0 && $untickedFar->isEmpty());
            $help = $showHelp ? $help : null;
        }

        $previous = $this->reconciliations->previous($reconciliation);

        return view('reconcile.working', [
            'reconciliation' => $reconciliation,
            'account' => $reconciliation->account,
            'rows' => $rows,
            'figures' => $figures,
            'help' => $help,
            'previous' => $previous,
            'owed' => ReconciliationService::printsOwed($reconciliation->account),
            'categories' => app(CategoryService::class)->choosable(),
        ]);
    }

    /** "Save my ticks", and "Finish" once the difference is zero. */
    public function ticks(Request $request, Reconciliation $reconciliation): RedirectResponse
    {
        $ids = array_values(array_filter((array) $request->input('ticked', []), static fn (mixed $id): bool => is_scalar($id) && ctype_digit((string) $id)));

        return $this->orBack(function () use ($request, $reconciliation, $ids): RedirectResponse {
            $saved = $this->reconciliations->saveTicks($reconciliation, array_map('intval', $ids));

            if ($request->input('then') === 'finish') {
                return $this->finished($reconciliation);
            }

            $figures = $this->reconciliations->figures($reconciliation);

            return redirect()->route('reconciliations.show', $reconciliation)
                ->with('status', $saved['ticked'] + $saved['unticked'] === 0 ? 'Your ticks are as they were.' : 'Saved your ticks.')
                ->with('status_detail', $figures->matches() ? 'The difference is $0.00: finish it below.' : 'The difference is '.$figures->difference()->format().'.');
        });
    }

    public function finish(Reconciliation $reconciliation): RedirectResponse
    {
        return $this->orBack(fn (): RedirectResponse => $this->finished($reconciliation));
    }

    /** Type what the statement has that Keep doesn't, and tick it (WM5). */
    public function missing(Request $request, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'payee' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string', 'max:40'],
            'memo' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'integer', Rule::exists('categories', 'id')],
        ], [
            'date.required' => 'Choose the date the statement shows.',
            'date.date_format' => 'Choose the date the statement shows.',
            'payee.required' => 'Type who it is from or to, as the statement shows it.',
            'amount.required' => 'Type the amount, with a minus sign for money out.',
            'category.exists' => 'That category no longer exists. Choose another.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($reconciliation, $data, $amount): RedirectResponse {
            $transaction = $this->reconciliations->addMissing($reconciliation, $data['date'], $amount, (string) $data['payee'], isset($data['category']) ? (int) $data['category'] : null, $data['memo'] ?? null);
            $figures = $this->reconciliations->figures($reconciliation);

            return redirect()->route('reconciliations.show', $reconciliation)
                ->with('status', "Added {$transaction->payee}, {$transaction->amount()->formatSigned()} on ".Show::shortDay($transaction->date).', and ticked it.')
                ->with('status_detail', $figures->matches() ? 'The difference is $0.00: finish it below.' : 'The difference is '.$figures->difference()->format().'.');
        });
    }

    /** Type the statement's end date or balance again (one typed wrong). */
    public function statement(Request $request, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'balance' => ['required', 'string', 'max:40'],
        ], [
            'date.required' => 'Type the statement\'s end date.',
            'date.date_format' => 'Type the statement\'s end date.',
            'balance.required' => 'Type the statement\'s closing balance.',
        ]);

        try {
            $typed = AmountParser::parse((string) $data['balance']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['balance' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($reconciliation, $data, $typed): RedirectResponse {
            $this->reconciliations->changeStatement($reconciliation, $data['date'], ReconciliationService::fromStatement($reconciliation->account, $typed));

            return redirect()->route('reconciliations.show', $reconciliation)->with('status', 'Saved the statement\'s date and balance.');
        });
    }

    /** "Leave it for later" saves nothing; "Start again" sets the unfinished one aside. */
    public function restart(Reconciliation $reconciliation): RedirectResponse
    {
        $account = $reconciliation->account;

        return $this->orBack(function () use ($reconciliation, $account): RedirectResponse {
            $this->reconciliations->discard($reconciliation);

            return redirect()->route('reconcile.create', ['account' => $account->id])
                ->with('status', 'Set the unfinished reconciliation aside. Its ticks are cleared.')
                ->with('status_detail', 'The history keeps a record of it.');
        });
    }

    /** "Reconcile it again": a finished statement, opened again with its ticks. */
    public function reopen(Reconciliation $reconciliation): RedirectResponse
    {
        return $this->orBack(function () use ($reconciliation): RedirectResponse {
            $this->reconciliations->reopen($reconciliation);

            return redirect()->route('reconciliations.show', $reconciliation)
                ->with('status', 'Reconciling the statement of '.Show::day($reconciliation->statement_date).' again.')
                ->with('status_detail', 'Its ticks are kept. Find what changed, then finish it at a difference of $0.00.');
        });
    }

    private function finished(Reconciliation $reconciliation): RedirectResponse
    {
        $this->reconciliations->finish($reconciliation);
        $figures = $this->reconciliations->figures($reconciliation);
        // What isn't ticked stays outstanding, for the next statement.
        $still = Transaction::query()->where('account_id', $reconciliation->account_id)->whereNull('reconciled_on')
            ->where('date', '<=', $reconciliation->statement_date->format('Y-m-d'))->orderBy('date')->orderBy('id')->get();

        $detail = sprintf(
            '%s matches the statement of %s: %s, %s ticked.',
            $reconciliation->account->name,
            Show::day($reconciliation->statement_date),
            $reconciliation->closingBalance()->format(),
            Show::count($figures->tickedCount, 'transaction'),
        );

        if ($still->isNotEmpty()) {
            $detail .= ' Still outstanding: '.Show::list($still->take(5)->map(fn (Transaction $t): string => $t->payee.' '.$t->amount()->formatSigned().' ('.Show::monthDay($t->date).')')->all())
                .($still->count() > 5 ? ', and '.Show::count($still->count() - 5, 'other') : '').', for the next statement.';
        }

        return redirect()->route('accounts.show', $reconciliation->account_id)
            ->with('status', 'Reconciled.')
            ->with('status_detail', $detail);
    }
}

<?php

namespace App\Http\Controllers;

use App\Balances\Balances;
use App\Models\Account;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Plan\Debt\InterestAndFees;
use App\Plan\Debt\Planner;
use App\Plan\Debt\StatementBalance;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * "Update to the statement's balance" on a loan's or a card's page (Keep
 * 0.4, plan decision X13; mockup XM33), in two steps without script: type
 * the statement's balance and its date and see the one transaction Keep
 * would add, then add it. The difference is worked out again when it is
 * added; if it changed meanwhile, the page shows the new one instead.
 */
class StatementBalanceController extends Controller
{
    public function __construct(
        private readonly StatementBalance $statement,
        private readonly Balances $balances,
    ) {}

    public function show(Account $account): View
    {
        abort_unless(Planner::isDebtKind($account), 404);
        $today = DateOnly::today()->format('Y-m-d');

        return view('plan.statement-balance', [
            'account' => $account,
            'today' => $today,
            'keepToday' => $this->balances->on($account, $today) ?? Money::zero(),
            'preview' => session('statement_preview'),
            'category' => app(InterestAndFees::class)->find(),
            'who' => auth()->user()?->name,
        ]);
    }

    public function store(Request $request, Account $account): RedirectResponse
    {
        abort_unless(Planner::isDebtKind($account), 404);
        $errors = [];
        $owed = null;
        $date = null;

        try {
            $owed = AmountParser::parse((string) $request->input('balance'));
        } catch (AmountException $e) {
            $errors['balance'] = trim((string) $request->input('balance')) === '' ? 'Enter the balance the statement shows as owed, such as 14,652.38.' : $e->getMessage();
        }

        try {
            $date = DateOnly::parse((string) $request->input('date'))->format('Y-m-d');
        } catch (InvalidArgumentException) {
            $errors['date'] = 'Choose the statement\'s date.';
        }

        if ($errors !== []) {
            return back()->withInput()->withErrors($errors);
        }

        try {
            $preview = $this->statement->preview($account, $owed, $date);
        } catch (KeepException $e) {
            return back()->withInput()->withErrors(['date' => $e->getMessage()]);
        }

        $shown = ['keep' => $preview['keep']->minor(), 'lender' => $preview['lender']->minor(), 'difference' => $preview['difference']->minor(), 'date' => $date];

        if ($request->input('step') !== 'add') {
            return back()->withInput()->with('statement_preview', $shown);
        }

        if ((string) $request->input('checked') !== (string) $preview['difference']->minor()) {
            return back()->withInput()->with('statement_preview', $shown)
                ->withErrors(['form' => 'The difference is now '.$preview['difference']->formatSigned().', not what was shown: check it, then add it.']);
        }

        try {
            $transaction = $this->statement->add($account, $owed, $date);
        } catch (KeepException $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('accounts.show', $account)
            ->with('status', 'Added '.$transaction->amount()->formatSigned().' on '.Show::shortDay($date).' in Interest and fees.')
            ->with('status_detail', $account->name.'\'s balance at the end of that day is now the statement\'s, '.$preview['lender']->format().'.');
    }
}

<?php

namespace App\Http\Controllers;

use Anvil\Platform\Backup\KeyCopy;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\SettingsStore;
use App\Balances\Balances;
use App\Budget\BudgetService;
use App\Http\Controllers\Concerns\ChoosesWhose;
use App\Imports\ImportHistory;
use App\Models\Account;
use App\Money\Money;
use App\Recurring\RecurringService;
use App\Reports\Chart;
use App\Reports\Reports;
use App\Sample\SampleHousehold;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\MonthRange;
use App\Support\WhatNeedsDoing;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Home, the first page after signing in (plan item 9): today's balances,
 * grouped, and the four tiles (cash, credit cards, what you own less what you
 * owe, what needs a category). The promise about the data folder is at the
 * bottom once there are balances (KM5).
 *
 * Keep 0.2 (plan item 6, mockup question VM16): the month's budget (spent of
 * budgeted in budgeted categories, what is left with rollovers, the
 * categories over), bills due in the next 7 days with transfers marked and
 * income shown apart, and anything not seen yet. Before any account exists
 * Home welcomes you, with "Look around with sample data" below the first
 * steps (V11, VM17).
 *
 * Keep 0.3 (the design critique; WM6, WM13): "What needs doing" leads, above
 * the figures (App\Support\WhatNeedsDoing): what needs a category, bills not
 * seen yet, categories over budget, a statement not reconciled or not
 * finished. The figures are Cash, Credit cards and Net worth; then six
 * months of money in and out as a chart drawn on the server (W8, W9).
 *
 * Keep 0.7 (plan section B, H6): the figures, the six months and the accounts
 * can be one Whose choice's. What needs doing, the budget and the bills stay
 * the household's.
 *
 * The owner (and no one else) is reminded here about backups until they are
 * set up, as in Anvil Books (see Anvil\Platform\Backup\KeyCopy).
 */
class HomeController extends Controller
{
    use ChoosesWhose;

    public function __invoke(Request $request, SettingsStore $settings, KeyCopy $copy, Balances $balances, ImportHistory $imports, BudgetService $budget, RecurringService $recurring, SampleHousehold $sample): View
    {
        $today = DateOnly::today();
        $choice = $this->whose($request);
        $whose = $choice['whose'];
        $started = Account::query()->active()->exists();
        $month = Month::of($today);
        $week = [];
        $income = [];
        $budgetMonth = null;
        $six = null;

        if ($started) {
            foreach ($recurring->coming($today, 7)['items'] as $entry) {
                $entry['item']->amount_minor < 0 ? $week[] = $entry : $income[] = $entry;
            }

            $budgetMonth = $budget->month($month);
            // Six months of money in and out, or fewer when the history is shorter (Keep 0.3, W8).
            $first = MonthRange::bounds()[0];
            $inOut = app(Reports::class)->inOut(max($first, Month::add($month, -5)), $month, $whose);
            $six = $inOut->isEmpty() ? null : ['report' => $inOut, 'chart' => Chart::inOut($inOut->rows, $inOut->partial, $today->format('Y-m-d'))];
        }

        return view('home', [
            'household' => $settings->business(),
            'backupReminder' => Gate::allows('manage-backups') ? $copy->reminder() : null,
            'dataDir' => DataDirectory::path(),
            'today' => $today,
            'home' => $started ? $balances->home($today, $whose) : null,
            'lastImports' => $started ? $imports->lastByAccount() : [],
            'latest' => $started ? $imports->latest() : null,
            'imports' => $imports,
            'month' => $month,
            'budget' => $budgetMonth,
            // Keep 0.7 (H6): the budget stays the household's; what of it one choice's accounts spent.
            'budgetSpentBy' => $budgetMonth === null || $whose->isEveryone() ? null : Money::sum($budget->spentBy($month, $whose)),
            'week' => $week,
            'income' => $income,
            'canSample' => ! $started && Gate::allows('manage-household') && $sample->canLoad(),
            'todo' => $started ? app(WhatNeedsDoing::class)->items($today, $budgetMonth) : [],
            'six' => $six,
        ] + $choice);
    }
}

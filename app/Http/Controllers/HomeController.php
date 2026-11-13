<?php

namespace App\Http\Controllers;

use Anvil\Platform\Backup\KeyCopy;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\SettingsStore;
use App\Balances\Balances;
use App\Budget\BudgetService;
use App\Imports\ImportHistory;
use App\Models\Account;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use App\Sample\SampleHousehold;
use App\Support\Month;
use Illuminate\Contracts\View\View;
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
 * Keep 0.3: an unfinished reconciliation shows as a line of "What needs
 * doing" above the figures (WM6). The rest of that list comes later (plan
 * step 9).
 *
 * The owner (and no one else) is reminded here about backups until they are
 * set up, as in Anvil Books (see Anvil\Platform\Backup\KeyCopy).
 */
class HomeController extends Controller
{
    public function __invoke(SettingsStore $settings, KeyCopy $copy, Balances $balances, ImportHistory $imports, BudgetService $budget, RecurringService $recurring, SampleHousehold $sample): View
    {
        $today = now()->toImmutable();
        $started = Account::query()->active()->exists();
        $month = Month::of($today);
        $week = [];
        $income = [];
        $notSeen = [];

        if ($started) {
            foreach ($recurring->coming($today, 7)['items'] as $entry) {
                $entry['item']->amount_minor < 0 ? $week[] = $entry : $income[] = $entry;
            }

            $notSeen = $recurring->notSeenYet($today);
        }

        return view('home', [
            'household' => $settings->business(),
            'backupReminder' => Gate::allows('manage-backups') ? $copy->reminder() : null,
            'dataDir' => DataDirectory::path(),
            'today' => $today,
            'home' => $started ? $balances->home($today) : null,
            'lastImports' => $started ? $imports->lastByAccount() : [],
            'latest' => $started ? $imports->latest() : null,
            'imports' => $imports,
            'month' => $month,
            'budget' => $started ? $budget->month($month) : null,
            'week' => $week,
            'income' => $income,
            'notSeen' => $notSeen,
            'canSample' => ! $started && $sample->canLoad(),
            // Keep 0.3 (WM6, WM13): an unfinished reconciliation is one line of "What needs doing".
            'unfinished' => $started ? app(ReconciliationService::class)->unfinished() : collect(),
        ]);
    }
}

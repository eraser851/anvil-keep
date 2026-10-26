<?php

namespace App\Http\Controllers;

use Anvil\Platform\Backup\KeyCopy;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\SettingsStore;
use App\Balances\Balances;
use App\Imports\ImportHistory;
use App\Models\Account;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * Home, the first page after signing in (plan item 9): today's balances,
 * grouped, and the four tiles (cash, credit cards, what you own less what you
 * owe, what needs a category). Before any account exists it shows how to
 * start instead, with no tiles of zeros and no sample data (mockup question
 * KM4). The promise about the data folder is at the bottom once there are
 * balances (KM5).
 *
 * The owner (and no one else) is reminded here about backups until they are
 * set up, as in Anvil Books (see Anvil\Platform\Backup\KeyCopy).
 */
class HomeController extends Controller
{
    public function __invoke(SettingsStore $settings, KeyCopy $copy, Balances $balances, ImportHistory $imports): View
    {
        $today = now();
        $started = Account::query()->active()->exists();

        return view('home', [
            'household' => $settings->business(),
            'backupReminder' => Gate::allows('manage-backups') ? $copy->reminder() : null,
            'dataDir' => DataDirectory::path(),
            'today' => $today,
            'home' => $started ? $balances->home($today) : null,
            'lastImports' => $started ? $imports->lastByAccount() : [],
            'latest' => $started ? $imports->latest() : null,
            'imports' => $imports,
        ]);
    }
}

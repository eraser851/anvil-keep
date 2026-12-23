<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActivityImportController;
use App\Http\Controllers\ActivityImportHistoryController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\BillsController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CashFlowController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CategoryTagController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\DocumentsPassphraseController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\FirstSignInController;
use App\Http\Controllers\GainsController;
use App\Http\Controllers\GaugeController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\HoldingController;
use App\Http\Controllers\HoldingMethodController;
use App\Http\Controllers\HoldingsController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\Install\CurrencyController;
use App\Http\Controllers\InvestmentActivityController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\PlannedItemController;
use App\Http\Controllers\PriceController;
use App\Http\Controllers\PriceImportController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\RecurringController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RuleController;
use App\Http\Controllers\SampleDataController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SpendingController;
use App\Http\Controllers\SplitController;
use App\Http\Controllers\StatementBalanceController;
use App\Http\Controllers\SubscriptionsController;
use App\Http\Controllers\TaxDocumentController;
use App\Http\Controllers\TaxesController;
use App\Http\Controllers\TaxGiftController;
use App\Http\Controllers\TaxListsController;
use App\Http\Controllers\TaxPackageController;
use App\Http\Controllers\TaxPaymentController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\VaultUnlockController;
use App\Http\Middleware\AsksToRemoveSampleData;
use App\Http\Middleware\EnsureStarterCategories;
use Illuminate\Support\Facades\Route;

// Keep's own setup step, in the shared wizard (see Anvil Books' docs/shared-platform.md,
// "The setup steps"): the currency. The rest of /install is the platform's.
Route::prefix('install')->name('install.')->middleware(['throttle:install', 'install.step:currency'])->group(function (): void {
    Route::get('/currency', [CurrencyController::class, 'show'])->name('currency');
    Route::post('/currency', [CurrencyController::class, 'store'])->name('currency.store');
});

// Keep's own pages need a signed-in person. Setup, signing in, the health check (/up)
// and the Settings pages for appearance, branding, export, backups and updates are the
// shared platform's (packages/platform/routes/web.php and packages/ui/routes/web.php).
// The first sign-in with a one-time code (Keep 0.7): choosing a password, the only page open until it is
// done (App\Http\Middleware\AdmitsHouseholdPeople); and the page a code past its 48 hours leads to.
Route::controller(FirstSignInController::class)->prefix('first-sign-in')->name('first-sign-in.')->group(function (): void {
    Route::get('/', 'show')->middleware('auth')->name('show');
    Route::post('/', 'store')->middleware('auth')->name('store');
    Route::get('/code-ran-out', 'expired')->name('expired');
});

// The first of Keep's pages a signed-in person opens adds the starter categories.
Route::middleware(['auth', EnsureStarterCategories::class])->group(function (): void {
    Route::get('/', HomeController::class)->name('home');

    // Spending: the transactions with filters, the month by category, and
    // categorizing many at once. Accounts, Imports and Categories are its tabs.
    Route::get('/spending', [SpendingController::class, 'index'])->name('spending');
    Route::post('/spending/categorize', [SpendingController::class, 'categorize'])->name('spending.categorize');

    Route::controller(AccountController::class)->prefix('accounts')->name('accounts.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->middleware('people:change')->middleware(AsksToRemoveSampleData::class)->name('create');
        Route::post('/', 'store')->middleware(AsksToRemoveSampleData::class)->name('store');
        Route::get('/{account}', 'show')->whereNumber('account')->name('show');
        Route::get('/{account}/edit', 'edit')->middleware('people:change')->whereNumber('account')->name('edit');
        Route::put('/{account}', 'update')->whereNumber('account')->name('update');
        Route::post('/{account}/archive', 'archive')->whereNumber('account')->name('archive');
        Route::post('/{account}/restore', 'restore')->whereNumber('account')->name('restore');
        Route::delete('/{account}', 'destroy')->whereNumber('account')->name('destroy');
        Route::post('/{account}/forget-ids', 'forgetIds')->whereNumber('account')->name('forget-ids');
    });

    // Reconciling an account against a statement (Keep 0.3, W6): start, tick, finish.
    Route::controller(ReconciliationController::class)->group(function (): void {
        Route::get('/reconcile', 'create')->middleware('people:change')->name('reconcile.create');
        Route::post('/reconcile', 'store')->name('reconcile.store');
        Route::prefix('reconciliations/{reconciliation}')->whereNumber('reconciliation')->name('reconciliations.')->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::post('/ticks', 'ticks')->name('ticks');
            Route::post('/finish', 'finish')->name('finish');
            Route::post('/missing', 'missing')->name('missing');
            Route::post('/statement', 'statement')->name('statement');
            Route::post('/restart', 'restart')->name('restart');
            Route::post('/reopen', 'reopen')->name('reopen');
        });
    });

    // Getting your data out (Keep 0.3, W7): transactions, budgets and categories as CSV.
    Route::get('/spending/export', [ExportController::class, 'create'])->name('spending.export');
    Route::get('/spending/export/file', [ExportController::class, 'download'])->name('spending.export.file');

    // Spending › Reports (Keep 0.3, W8 and W9; WM8): three reports, each with its table as a CSV file.
    Route::controller(ReportController::class)->prefix('spending/reports')->name('reports.')->group(function (): void {
        Route::get('/', 'spending')->name('spending');
        Route::get('/in-and-out', 'inOut')->name('in-out');
        Route::get('/net-worth', 'netWorth')->name('net-worth');
    });

    Route::controller(TransactionController::class)->prefix('transactions')->name('transactions.')->group(function (): void {
        Route::get('/new', 'create')->middleware('people:change')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{transaction}', 'edit')->whereNumber('transaction')->name('edit');
        Route::put('/{transaction}', 'update')->whereNumber('transaction')->name('update');
        Route::get('/{transaction}/delete', 'confirmDelete')->middleware('people:change')->whereNumber('transaction')->name('delete');
        Route::delete('/{transaction}', 'destroy')->whereNumber('transaction')->name('destroy');
    });

    // Files kept with a transaction (Keep 0.4, X15): attach, open or download, and remove after
    // asking. A file is only ever found under its own transaction (scoped bindings).
    Route::controller(AttachmentController::class)->prefix('transactions/{transaction}/attachments')->whereNumber('transaction')->name('transactions.attachments.')->scopeBindings()->group(function (): void {
        Route::post('/', 'store')->name('store');
        Route::get('/{attachment}', 'show')->middleware('people:files')->whereNumber('attachment')->name('show');
        Route::get('/{attachment}/remove', 'confirmRemove')->middleware('people:change')->whereNumber('attachment')->name('remove');
        Route::delete('/{attachment}', 'destroy')->whereNumber('attachment')->name('destroy');
    });

    Route::controller(TransferController::class)->group(function (): void {
        Route::get('/transfers/new', 'create')->middleware('people:change')->name('transfers.create');
        Route::post('/transfers', 'store')->name('transfers.store');
        Route::get('/transactions/{transaction}/transfer', 'mark')->middleware('people:change')->whereNumber('transaction')->name('transactions.transfer');
        Route::post('/transactions/{transaction}/transfer', 'storeMark')->whereNumber('transaction')->name('transactions.transfer.store');
        Route::post('/transactions/{transaction}/unlink', 'unlink')->whereNumber('transaction')->name('transactions.unlink');
    });

    Route::controller(CategoryController::class)->prefix('categories')->name('categories.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{category}', 'update')->whereNumber('category')->name('update');
        Route::post('/{category}/retire', 'retire')->whereNumber('category')->name('retire');
        Route::post('/{category}/restore', 'restore')->whereNumber('category')->name('restore');
        Route::delete('/{category}', 'destroy')->whereNumber('category')->name('destroy');
    });
    // Keep 0.6 (Z4): a category's suggested tax tag, and tagging past transactions after a preview.
    Route::controller(CategoryTagController::class)->prefix('categories/{category}/tax-tag')->whereNumber('category')->name('categories.tag')->group(function (): void {
        Route::get('/', 'show')->middleware('people:change')->name('');
        Route::put('/', 'update')->name('.update');
        Route::post('/past', 'apply')->name('.past');
    });

    // Importing a statement, in steps: the file waits in the data folder between them
    // (App\Imports\PendingImports), under a random name that only its owner can use.
    Route::controller(ImportController::class)->prefix('imports')->name('imports.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->middleware('people:change')->middleware(AsksToRemoveSampleData::class)->name('create');
        Route::post('/', 'upload')->middleware(AsksToRemoveSampleData::class)->name('upload');

        Route::prefix('pending/{token}')->where(['token' => '[0-9a-f]{32}'])->name('pending.')->group(function (): void {
            Route::get('/accounts', 'accounts')->middleware('people:change')->name('accounts');
            Route::post('/accounts', 'saveAccounts')->name('accounts.store');
            Route::get('/columns', 'columns')->middleware('people:change')->name('columns');
            Route::post('/columns', 'saveColumns')->name('columns.store');
            Route::get('/categories', 'categories')->middleware('people:change')->name('categories');
            Route::post('/categories', 'saveCategories')->name('categories.store');
            Route::get('/review', 'review')->middleware('people:change')->name('review');
            Route::post('/', 'commit')->name('commit');
            Route::delete('/', 'cancel')->name('cancel');
        });

        Route::get('/{import}', 'show')->whereNumber('import')->name('show');
        Route::post('/{import}/rows/{row}/keep', 'keepRow')->whereNumber(['import', 'row'])->name('rows.keep');
        Route::get('/{import}/undo', 'confirmUndo')->middleware('people:change')->whereNumber('import')->name('undo');
        Route::post('/{import}/undo', 'undo')->whereNumber('import')->name('undo.store');
    });

    // Splitting a transaction into categories, and rebalancing the lines after its amount changes (Keep 0.2, V4).
    Route::get('/transactions/{transaction}/split', [TransactionController::class, 'split'])->middleware('people:change')->whereNumber('transaction')->name('transactions.split');
    Route::controller(SplitController::class)->prefix('transactions/{transaction}')->whereNumber('transaction')->name('transactions.')->group(function (): void {
        Route::post('/unsplit', 'destroy')->name('unsplit');
        Route::get('/rebalance', 'rebalance')->middleware('people:change')->name('rebalance');
        Route::post('/rebalance', 'saveRebalance')->name('rebalance.store');
    });

    // Spending › Rules (Keep 0.2, V6) and Spending › Subscriptions (V9).
    Route::controller(RuleController::class)->prefix('spending/rules')->name('rules.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->middleware('people:change')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/apply', 'preview')->middleware('people:change')->name('apply');
        Route::post('/apply', 'apply')->name('apply.store');
        Route::get('/{rule}/edit', 'edit')->middleware('people:change')->whereNumber('rule')->name('edit');
        Route::put('/{rule}', 'update')->whereNumber('rule')->name('update');
        Route::post('/{rule}/move', 'move')->whereNumber('rule')->name('move');
        Route::post('/{rule}/toggle', 'toggle')->whereNumber('rule')->name('toggle');
        Route::delete('/{rule}', 'destroy')->whereNumber('rule')->name('destroy');
    });
    Route::get('/spending/subscriptions', SubscriptionsController::class)->name('subscriptions');

    // Budget: the month, setting it up, a category's rollover, and envelope mode's moves (Keep 0.2, V1 to V3).
    Route::controller(BudgetController::class)->prefix('budget')->group(function (): void {
        Route::get('/', 'index')->name('budget');
        Route::get('/setup', 'setup')->middleware('people:change')->name('budget.setup');
        Route::post('/setup', 'saveSetup')->name('budget.setup.store');
        Route::get('/categories/{category}', 'category')->whereNumber('category')->name('budget.category');
        Route::post('/categories/{category}/rollover', 'rollover')->whereNumber('category')->name('budget.rollover');
        Route::post('/moves', 'move')->name('budget.moves.store');
    });

    // Budget › Bills: the calendar, what repeats, and items added by hand (Keep 0.2, V8 and V10).
    Route::controller(BillsController::class)->prefix('budget/bills')->name('bills.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->middleware('people:change')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{item}/edit', 'edit')->middleware('people:change')->whereNumber('item')->name('edit');
        Route::put('/{item}', 'update')->whereNumber('item')->name('update');
        Route::post('/{item}/cancel', 'cancel')->whereNumber('item')->name('cancel');
        Route::post('/{item}/review', 'review')->whereNumber('item')->name('review');
        Route::delete('/{item}', 'destroy')->whereNumber('item')->name('destroy');
        // Keep 0.4 (X9): one expected date skipped, or the skip undone.
        Route::post('/{item}/skip', 'skip')->whereNumber('item')->name('skip');
        Route::post('/{item}/unskip', 'unskip')->whereNumber('item')->name('unskip');
    });
    // Keep 0.4 (X9): one-time expected items, counted in cash flow until linked to what paid them.
    Route::controller(PlannedItemController::class)->prefix('budget/bills/once')->name('planned.')->group(function (): void {
        Route::get('/new', 'create')->middleware('people:change')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{planned}/edit', 'edit')->middleware('people:change')->whereNumber('planned')->name('edit');
        Route::put('/{planned}', 'update')->whereNumber('planned')->name('update');
        Route::delete('/{planned}', 'destroy')->whereNumber('planned')->name('destroy');
        Route::get('/{planned}/link', 'link')->middleware('people:change')->whereNumber('planned')->name('link');
        Route::post('/{planned}/link', 'saveLink')->whereNumber('planned')->name('link.store');
    });
    Route::controller(RecurringController::class)->prefix('budget/bills/repeats')->name('recurring.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/confirm', 'confirm')->name('confirm');
        Route::post('/dismiss', 'dismiss')->name('dismiss');
    });

    // Settings › People (Keep 0.7, plan section B): the owner's alone, "What they did" included. The
    // answer to a form that makes a one-time code is the page that shows it, once.
    Route::controller(PeopleController::class)->prefix('settings/people')->middleware('people:owner')->name('people.')->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{person}', 'edit')->whereNumber('person')->name('edit');
        Route::put('/{person}', 'update')->whereNumber('person')->name('update');
        Route::post('/{person}/code', 'code')->whereNumber('person')->name('code');
        Route::post('/{person}/turn-on', 'turnOn')->whereNumber('person')->name('turn-on');
        Route::post('/{person}/turn-off', 'turnOff')->whereNumber('person')->name('turn-off');
        Route::delete('/{person}', 'destroy')->whereNumber('person')->name('destroy');
        Route::get('/{person}/history', 'history')->whereNumber('person')->name('history');
    });

    // Settings › Documents passphrase (Keep 0.7, plan section C, H15): the owner's alone. Turning it on is two
    // pages; a recovery key is on the page that answers, on its printed sheet and in its file, and nowhere after.
    Route::controller(DocumentsPassphraseController::class)->prefix('settings/documents-passphrase')->middleware('people:owner')->name('passphrase.')->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::get('/set', 'create')->name('create');
        Route::post('/set', 'choose')->name('choose');
        Route::get('/recovery-key', 'recoveryKey')->name('recovery-key');
        Route::post('/recovery-key', 'confirm')->name('confirm');
        Route::get('/recovery-key/print', 'printSheet')->name('recovery-key.sheet');
        Route::post('/recovery-key/print', 'printSheet')->name('recovery-key.print');
        Route::post('/recovery-key/file', 'file')->name('recovery-key.file');
        Route::get('/change', 'edit')->name('edit');
        Route::post('/change', 'update')->name('update');
        Route::get('/new-recovery-key', 'confirmNewKey')->name('new-key');
        Route::post('/new-recovery-key', 'makeNewKey')->name('new-key.make');
        Route::get('/off', 'confirmOff')->name('off');
        Route::post('/off', 'turnOff')->name('turn-off');
        Route::get('/older-backups', 'olderBackups')->name('older-backups');
        Route::delete('/older-backups', 'removeOlderBackups')->name('older-backups.remove');
    });

    // Sample data (Keep 0.2, V11): offered on an install with no accounts, removed in one step.
    Route::controller(SampleDataController::class)->prefix('sample')->name('sample.')->group(function (): void {
        Route::post('/', 'store')->middleware('people:owner')->name('store');
        Route::get('/remove', 'confirm')->middleware('people:owner')->name('remove');
        Route::delete('/', 'destroy')->middleware('people:owner')->name('destroy');
    });

    // Plan › Goals, with the emergency-fund gauge (Keep 0.4, X2 to X4). Plan is in the
    // navigation again from the plan's step 11 (X18); /plan is its Goals tab.
    Route::get('/plan', [GoalController::class, 'index'])->name('plan');
    Route::controller(GoalController::class)->prefix('plan/goals')->name('goals.')->group(function (): void {
        Route::get('/new', 'create')->middleware('people:change')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{goal}', 'show')->whereNumber('goal')->name('show');
        Route::get('/{goal}/edit', 'edit')->middleware('people:change')->whereNumber('goal')->name('edit');
        Route::put('/{goal}', 'update')->whereNumber('goal')->name('update');
        Route::post('/{goal}/status', 'status')->whereNumber('goal')->name('status');
        Route::delete('/{goal}', 'destroy')->whereNumber('goal')->name('destroy');
        Route::post('/{goal}/entries', 'storeEntry')->whereNumber('goal')->name('entries.store');
        Route::delete('/{goal}/entries/{entry}', 'destroyEntry')->whereNumber(['goal', 'entry'])->name('entries.destroy');
    });
    Route::controller(GaugeController::class)->prefix('plan/emergency-fund')->group(function (): void {
        Route::get('/', 'show')->name('gauge');
        Route::post('/', 'save')->name('gauge.save');
        Route::get('/essential', 'essential')->middleware('people:change')->name('gauge.essential');
        Route::post('/essential', 'saveEssential')->name('gauge.essential.store');
    });
    // Plan › Debt (Keep 0.4, X10 to X13): the debts' terms, a plan worked out with the three
    // orders side by side, its schedule, keeping it and tracking it, the plans kept before.
    Route::controller(DebtController::class)->prefix('plan/debt')->group(function (): void {
        Route::get('/', 'index')->name('plan.debt');
        Route::get('/new', 'create')->middleware('people:change')->name('plan.debt.new');
        Route::get('/schedule', 'schedule')->name('plan.debt.schedule');
        Route::post('/plans', 'store')->name('plan.debt.store');
        Route::get('/plans/{plan}', 'show')->whereNumber('plan')->name('plan.debt.show');
        Route::get('/terms/{account}', 'terms')->middleware('people:change')->whereNumber('account')->name('plan.debt.terms');
        Route::put('/terms/{account}', 'saveTerms')->whereNumber('account')->name('plan.debt.terms.store');
    });

    // Plan › Investments (Keep 0.5, plan step 8): the activity list, the form for every kind
    // (the kind first, then only its fields, with a preview), choosing a sale's lots, and the
    // securities. Step 11: /plan/investments is Holdings (what each account holds on a day, its
    // value, basis and unrealized gain), and Gains has realized, unrealized, the summary for a tax
    // year and the received coins.
    Route::get('/plan/investments', [HoldingsController::class, 'index'])->name('plan.investments');
    // A holding: one security in one investment account on a day, its lots, value over time and activity.
    Route::get('/plan/investments/holdings/{account}/{security}', [HoldingController::class, 'show'])->whereNumber(['account', 'security'])->name('plan.investments.holding');
    Route::controller(GainsController::class)->prefix('plan/investments/gains')->name('plan.investments.gains')->group(function (): void {
        Route::get('/', 'realized');
        Route::get('/unrealized', 'unrealized')->name('.unrealized');
        Route::get('/summary', 'summary')->name('.summary');
        Route::get('/received', 'received')->name('.received');
        // Step 14: "How Keep works out gains", the rules behind these pages in words.
        Route::get('/how', 'how')->name('.how');
        Route::get('/export', 'export')->name('.export');
    });
    Route::controller(InvestmentActivityController::class)->prefix('plan/investments/activity')->name('plan.investments.activity')->group(function (): void {
        Route::get('/', 'index');
        Route::get('/new', 'create')->middleware('people:change')->name('.create');
        Route::get('/new/{kind}', 'form')->middleware('people:change')->where('kind', '[a-z_]+')->name('.form');
        Route::post('/new/{kind}', 'store')->where('kind', '[a-z_]+')->name('.store');
        Route::get('/{activity}/edit', 'edit')->middleware('people:change')->whereNumber('activity')->name('.edit');
        Route::put('/{activity}', 'update')->whereNumber('activity')->name('.update');
        Route::get('/{activity}/delete', 'confirmDelete')->middleware('people:change')->whereNumber('activity')->name('.delete');
        Route::delete('/{activity}', 'destroy')->whereNumber('activity')->name('.destroy');
        Route::get('/{activity}/lots', 'lots')->middleware('people:change')->whereNumber('activity')->name('.lots');
        Route::post('/{activity}/lots', 'saveLots')->whereNumber('activity')->name('.lots.store');
    });
    // Plan › Investments › Activity › Import (Keep 0.5, plan step 10, mockups YM26 to YM28): an investment
    // account's activity file in steps (choose, the columns and actions, the review, then the button).
    Route::controller(ActivityImportController::class)->prefix('plan/investments/activity/import')->name('plan.investments.activity.import')->group(function (): void {
        Route::get('/', 'create')->middleware('people:change');
        Route::post('/', 'upload')->name('.upload');
        Route::prefix('{token}')->where(['token' => '[0-9a-f]{32}'])->group(function (): void {
            Route::get('/map', 'map')->middleware('people:change')->name('.map');
            Route::post('/map', 'saveMap')->name('.map.store');
            Route::get('/review', 'review')->middleware('people:change')->name('.review');
            Route::post('/review', 'saveReview')->name('.review.store');
            Route::post('/', 'commit')->name('.commit');
            Route::delete('/', 'cancel')->name('.cancel');
        });
    });
    // Plan › Investments › Activity › Imports (Keep 0.5, the follow-up to step 10, plan section G): the
    // activity files imported, by account, and undoing one as a whole.
    Route::controller(ActivityImportHistoryController::class)->prefix('plan/investments/activity/imports')->name('plan.investments.activity.imports')->group(function (): void {
        Route::get('/', 'index');
        Route::get('/{import}/undo', 'confirmUndo')->middleware('people:change')->whereNumber('import')->name('.undo');
        Route::post('/{import}/undo', 'undo')->whereNumber('import')->name('.undo.store');
    });
    Route::controller(SecurityController::class)->prefix('plan/investments/securities')->name('plan.investments.securities')->group(function (): void {
        Route::get('/', 'index');
        Route::get('/new', 'create')->middleware('people:change')->name('.create');
        Route::post('/', 'store')->name('.store');
        Route::get('/{security}/edit', 'edit')->middleware('people:change')->whereNumber('security')->name('.edit');
        Route::put('/{security}', 'update')->whereNumber('security')->name('.update');
        Route::post('/{security}/retire', 'retire')->whereNumber('security')->name('.retire');
        Route::post('/{security}/unretire', 'unretire')->whereNumber('security')->name('.unretire');
        Route::get('/{security}/delete', 'confirmDelete')->middleware('people:change')->whereNumber('security')->name('.delete');
        Route::delete('/{security}', 'destroy')->whereNumber('security')->name('.destroy');
    });
    // Plan › Investments › Prices (Keep 0.5, plan step 9, mockups YM31 to YM34): the latest price of
    // each security, one security's prices, a price by hand (one per security per day), and a price
    // file or a broker's positions file in steps (choose, match the columns, preview, then the button).
    Route::controller(PriceController::class)->prefix('plan/investments/prices')->name('plan.investments.prices')->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store')->name('.store');
        Route::get('/{price}/edit', 'edit')->middleware('people:change')->whereNumber('price')->name('.edit');
        Route::put('/{price}', 'update')->whereNumber('price')->name('.update');
        Route::delete('/{price}', 'destroy')->whereNumber('price')->name('.destroy');
    });
    Route::controller(PriceImportController::class)->prefix('plan/investments/prices/import')->name('plan.investments.prices.import')->group(function (): void {
        Route::get('/', 'create')->middleware('people:change');
        Route::post('/', 'upload')->name('.upload');
        Route::prefix('{token}')->where(['token' => '[0-9a-f]{32}'])->group(function (): void {
            Route::get('/columns', 'columns')->middleware('people:change')->name('.columns');
            Route::post('/columns', 'saveColumns')->name('.columns.store');
            Route::get('/preview', 'preview')->middleware('people:change')->name('.preview');
            Route::post('/', 'commit')->name('.commit');
            Route::delete('/', 'cancel')->name('.cancel');
        });
    });
    Route::put('/accounts/{account}/methods', [HoldingMethodController::class, 'update'])->whereNumber('account')->name('accounts.methods');
    // "Update to the statement's balance" on a loan's or a card's page (X13).
    Route::get('/accounts/{account}/statement-balance', [StatementBalanceController::class, 'show'])->middleware('people:change')->whereNumber('account')->name('accounts.statement');
    Route::post('/accounts/{account}/statement-balance', [StatementBalanceController::class, 'store'])->whereNumber('account')->name('accounts.statement.store');

    // Plan › Cash flow (Keep 0.4, X5 to X8): 30, 60 or 90 days, which accounts, each one's
    // cushion and warning, and what happened to an overdue bill.
    Route::controller(CashFlowController::class)->prefix('plan/cash-flow')->group(function (): void {
        Route::get('/', 'index')->name('cash-flow');
        Route::get('/accounts', 'choose')->middleware('people:change')->name('cash-flow.choose');
        Route::post('/accounts', 'accounts')->name('cash-flow.accounts');
        Route::post('/accounts/{account}', 'line')->whereNumber('account')->name('cash-flow.line');
        Route::get('/overdue/{item}', 'overdue')->middleware('people:change')->whereNumber('item')->name('cash-flow.overdue');
        Route::post('/overdue/{item}', 'resolve')->whereNumber('item')->name('cash-flow.overdue.store');
    });

    // Taxes (Keep 0.6): back in the navigation (it left in 0.3, W12) with Year, Tags, Payments and Gains.
    Route::controller(TaxesController::class)->prefix('taxes')->group(function (): void {
        Route::get('/', 'year')->name('taxes');
        Route::get('/tags', 'index')->name('taxes.tags');
        Route::post('/tags', 'store')->name('taxes.tags.store');
        Route::post('/tags/starters', 'starters')->name('taxes.tags.starters');
        Route::post('/tags/not-now', 'notNow')->name('taxes.tags.not-now');
        Route::get('/tags/{tag}', 'items')->whereNumber('tag')->name('taxes.tags.show');
        Route::get('/tags/{tag}/edit', 'edit')->middleware('people:change')->whereNumber('tag')->name('taxes.tags.edit');
        Route::put('/tags/{tag}', 'update')->whereNumber('tag')->name('taxes.tags.update');
        Route::post('/tags/{tag}/move', 'move')->whereNumber('tag')->name('taxes.tags.move');
        Route::post('/tags/{tag}/retire', 'retire')->whereNumber('tag')->name('taxes.tags.retire');
        Route::post('/tags/{tag}/restore', 'restore')->whereNumber('tag')->name('taxes.tags.restore');
        Route::delete('/tags/{tag}', 'destroy')->whereNumber('tag')->name('taxes.tags.destroy');
    });

    // Keep 0.6, step 8: Taxes › Payments (payments, targets, copied periods, withholding), the
    // Year tab's lists (medical, charitable giving, money in by category), gifts not in money
    // typed by hand, and Taxes › Gains (0.5's summary for a tax year).
    Route::controller(TaxPaymentController::class)->prefix('taxes/payments')->name('taxes.payments')->group(function (): void {
        Route::get('/', 'index');
        Route::get('/paychecks', 'paychecks')->name('.paychecks');
        Route::get('/new', 'create')->middleware('people:change')->name('.create');
        Route::post('/', 'store')->name('.store');
        Route::post('/copy', 'copy')->name('.copy');
        Route::get('/target', 'target')->middleware('people:change')->name('.target');
        Route::post('/target', 'saveTarget')->name('.target.store');
        Route::delete('/target/{target}', 'removeTarget')->whereNumber('target')->name('.target.destroy');
        Route::get('/{payment}/edit', 'edit')->middleware('people:change')->whereNumber('payment')->name('.edit');
        Route::put('/{payment}', 'update')->whereNumber('payment')->name('.update');
        Route::delete('/{payment}', 'destroy')->whereNumber('payment')->name('.destroy');
    });
    Route::controller(TaxListsController::class)->prefix('taxes')->group(function (): void {
        Route::get('/medical', 'medical')->name('taxes.medical');
        Route::get('/charitable', 'charitable')->name('taxes.charitable');
        Route::get('/income', 'income')->name('taxes.income');
        Route::get('/gains', 'gains')->name('taxes.gains');
    });
    Route::controller(TaxGiftController::class)->prefix('taxes/charitable/gifts')->name('taxes.gifts')->group(function (): void {
        Route::get('/new', 'create')->middleware('people:change')->name('.create');
        Route::post('/', 'store')->name('.store');
        Route::get('/{item}/edit', 'edit')->middleware('people:change')->whereNumber('item')->name('.edit');
        Route::put('/{item}', 'update')->whereNumber('item')->name('.update');
        Route::delete('/{item}', 'destroy')->whereNumber('item')->name('.destroy');
    });

    // Keep 0.6, step 7: Taxes › Documents, the vault (plan section B, Z7 and Z8). A document's file
    // is decrypted only as it is sent to the person signed in.
    Route::controller(TaxDocumentController::class)->prefix('taxes/documents')->name('taxes.documents')->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store')->name('.store');
        Route::post('/copy', 'copy')->name('.copy');
        Route::get('/download', 'download')->middleware('people:files')->name('.download');
        Route::post('/check', 'check')->middleware('people:files')->name('.check');
        Route::get('/{document}', 'show')->whereNumber('document')->name('.show');
        Route::put('/{document}', 'update')->whereNumber('document')->name('.update');
        Route::put('/{document}/links', 'links')->whereNumber('document')->name('.links');
        Route::post('/{document}/file', 'addFile')->whereNumber('document')->name('.file');
        Route::get('/{document}/open', 'open')->middleware('people:files')->whereNumber('document')->name('.open');
        Route::post('/{document}/remove', 'remove')->whereNumber('document')->name('.remove');
        Route::post('/{document}/restore', 'restore')->whereNumber('document')->name('.restore');
        Route::get('/{document}/delete', 'confirmDelete')->middleware('people:change')->whereNumber('document')->name('.delete');
        Route::delete('/{document}', 'destroy')->whereNumber('document')->name('.destroy');
    });

    // Keep 0.7, step 5 (plan section C; mockups documents-locked and documents-recover): unlocking the vault
    // for this session, with the passphrase or the recovery key, and locking it. Whoever may open files.
    Route::controller(VaultUnlockController::class)->prefix('taxes/documents')->middleware('people:files')->name('taxes.documents.')->group(function (): void {
        Route::post('/unlock', 'unlock')->name('unlock');
        Route::get('/recover', 'recovering')->name('recover');
        Route::post('/recover', 'recover')->name('recover.store');
        Route::post('/lock', 'lock')->name('lock');
    });

    // Keep 0.6, step 9: Taxes › Package, a ZIP for a tax year made on request and not kept (plan section F, Z14 to Z16).
    Route::controller(TaxPackageController::class)->prefix('taxes/package')->name('taxes.package')->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'make')->name('.make');
        Route::get('/changes', 'changes')->name('.changes');
    });

    // Settings: one page that leads to each of the shared platform's settings pages, and
    // Keep's own household settings (tidy payee names, V5).
    Route::get('/settings', SettingsController::class)->name('settings');
    Route::post('/settings/payees', [SettingsController::class, 'payees'])->name('settings.payees');
    Route::post('/settings/payees/tidy', [SettingsController::class, 'tidyExisting'])->name('settings.payees.tidy');
});

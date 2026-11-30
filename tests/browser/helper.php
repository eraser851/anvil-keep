<?php

/*
 * Small jobs inside the app under test, for the browser test (tests/browser).
 * It runs with the same environment as the test's servers, so it uses the same
 * key and the same throwaway database. It never runs against a real install:
 * tests/browser/app.cjs makes the data folder and starts it.
 *
 *   php tests/browser/helper.php custom-cookie <json>
 *       The anvil_custom cookie's value for a Custom theme, encrypted as the app
 *       encrypts it, so the setup pages can be seen in a Custom theme before there
 *       is an account to save one with.
 *
 *   php tests/browser/helper.php add-person <name> <email>
 *       A second person, who is not the owner (the owner is the first account),
 *       with the password in ANVIL_BROWSER_PASSWORD. For the pages only the owner
 *       may open, which answer anyone else with the 403 page.
 *
 *   php tests/browser/helper.php ids
 *       Keep's own: once the sample household is loaded (the test presses Home's
 *       "Look around with sample data"), the ids of the records its pages are
 *       about, as JSON.
 *
 *   php tests/browser/helper.php budget-mode <classic|envelope>
 *       Keep's own: the household's budget type, for envelope mode's page.
 *
 *   php tests/browser/helper.php reconcile
 *       Keep's own (0.3): with the sample loaded, a statement of Everyday Checking
 *       reconciled, and the next one started and ticked except its last days, $2.00
 *       apart, so the working list and its help can be seen; and a waiting QIF
 *       file from another app (the fixture's sample) for its categories step and
 *       review. Prints the ids and the waiting file's name as JSON.
 *
 *   php tests/browser/helper.php plan-goals
 *       Keep's own (0.4, step 7): with the sample loaded, the fixture's four goals and
 *       their entries, no essential category marked yet (the gauge's first use).
 *       Prints their ids as JSON.
 *
 *   php tests/browser/helper.php plan-essentials
 *       Keep's own (0.4, step 7): the suggested essential categories saved.
 *
 *   php tests/browser/helper.php plan-cash-flow
 *       Keep's own (0.4, step 8): Wallet cash's $25.00 cushion with its warning on, a
 *       one-time item, the next Spotify skipped. Prints the one-time item's id and an
 *       overdue bill, as JSON.
 */

use App\Imports\PendingImports;
use App\Models\Account;
use App\Models\Goal;
use App\Models\RecurringItem;
use App\Money\Money;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Gauge\Gauge;
use App\Plan\Goals\GoalService;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = $argv[1] ?? '';

if ($command === 'custom-cookie' && isset($argv[2])) {
    $encrypter = app('encrypter');
    echo $encrypter->encrypt(CookieValuePrefix::create('anvil_custom', $encrypter->getKey()).$argv[2], false);
    exit(0);
}

if ($command === 'add-person' && isset($argv[2], $argv[3])) {
    $password = (string) getenv('ANVIL_BROWSER_PASSWORD');

    if (strlen($password) < 12) {
        fwrite(STDERR, "ANVIL_BROWSER_PASSWORD must hold a password of 12 characters or more.\n");
        exit(2);
    }

    DB::table('users')->insert([
        'name' => $argv[2],
        'email' => $argv[3],
        'password' => Hash::make($password),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    exit(0);
}

if ($command === 'ids') {
    $find = static fn (string $table, string $column, string $value): ?int => ($id = DB::table($table)->where($column, $value)->value('id')) === null ? null : (int) $id;

    echo json_encode([
        'checking' => $find('accounts', 'name', 'Everyday Checking'),
        'costco' => DB::table('transactions')->where('payee', 'Costco')->where('date', '2026-10-18')->value('id'),
        'plain' => DB::table('transactions')->where('payee', 'Trader Joe S')->where('date', '2026-10-02')->value('id'),
        'transfer' => DB::table('transactions')->whereNotNull('transfer_peer_id')->where('amount_minor', '<', 0)->orderByDesc('date')->value('id'),
        'import' => $find('imports', 'file_name', 'northfield-checking-oct-2026.csv'),
        'rule' => $find('rules', 'name', 'Costco'),
        'item' => $find('recurring_items', 'name', 'Spotify'),
        'travel' => DB::table('categories')->where('name', 'Travel')->value('id'),
    ], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'reconcile') {
    $service = app(ReconciliationService::class);
    $account = Account::query()->where('name', 'Everyday Checking')->firstOrFail();
    $last = (string) DB::table('transactions')->where('account_id', $account->id)->max('date');
    $end = CarbonImmutable::parse($last)->subDays(4)->format('Y-m-d');
    $first = CarbonImmutable::parse($end)->subMonth()->format('Y-m-d');

    $done = $service->start($account, $first, Money::zero());
    $service->saveTicks($done, $service->rows($done)->modelKeys());
    $service->changeStatement($done, $first, $service->figures($done)->ticked);
    $service->finish($done);

    $open = $service->start($account, $end, Money::zero());
    $near = CarbonImmutable::parse($end)->subDays(3)->format('Y-m-d');
    $service->saveTicks($open, $service->rows($open)->filter(fn ($t): bool => $t->date->format('Y-m-d') < $near)->modelKeys());
    $service->changeStatement($open, $end, $service->figures($open)->ticked->minus(Money::of('2.00')));

    $owner = (int) DB::table('users')->orderBy('id')->value('id');
    $pending = app(PendingImports::class);
    $token = $pending->put('checking.qif', (string) file_get_contents(__DIR__.'/../Support/HouseholdStatements/samples/checking.qif'), null, $owner);
    $pending->choose($pending->find($token, $owner), ['source' => 'qif']);
    $reviewToken = $pending->put('checking.qif', (string) file_get_contents(__DIR__.'/../Support/HouseholdStatements/samples/checking.qif'), $account->id, $owner);
    $pending->choose($pending->find($reviewToken, $owner), ['source' => 'qif']);

    echo json_encode([
        'open' => $open->id,
        'reconciled' => DB::table('transactions')->where('reconciliation_id', $done->id)->orderBy('id')->value('id'),
        'qif' => $token,
        'qifReview' => $reviewToken,
    ], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'plan-goals') {
    // Keep 0.4: with the sample loaded, the fixture's four goals (the emergency fund a whole
    // account, two earmarked in Joint Savings, one by hand), no essential category marked yet.
    $service = app(GoalService::class);
    $account = static fn (string $name): int => Account::query()->where('name', $name)->firstOrFail()->id;
    $fund = $service->add(['name' => 'Emergency fund', 'target' => null, 'target_months' => 4, 'money' => Goal::WHOLE, 'account_id' => $account('Emergency Fund'), 'is_emergency' => true, 'starts_on' => '2026-10-24']);
    $trip = $service->add(['name' => 'San Diego trip', 'target' => Money::of('1500'), 'target_date' => '2027-01-14', 'money' => Goal::EARMARK, 'account_id' => $account('Joint Savings'), 'starts_on' => '2026-06-04']);
    $car = $service->add(['name' => 'Next car', 'target' => Money::of('9000'), 'target_date' => '2026-09-30', 'money' => Goal::EARMARK, 'account_id' => $account('Joint Savings'), 'starts_on' => '2026-01-15']);
    $laptop = $service->add(['name' => 'New laptop', 'target' => Money::of('1800'), 'target_date' => '2027-03-31', 'money' => Goal::BY_HAND, 'starts_on' => '2026-08-01']);

    foreach ([[$trip, '2026-06-04', '400', 'June'], [$trip, '2026-08-04', '400', 'August'], [$trip, '2026-10-04', '400', 'October'], [$car, '2026-01-15', '2500', 'Bonus'], [$car, '2026-04-30', '2000', 'Tax refund'], [$car, '2026-06-15', '2000', null], [$car, '2026-07-20', '1000', null], [$car, '2026-08-20', '-500', 'Taken back for the dentist'], [$laptop, '2026-08-30', '300', 'Cash in the drawer'], [$laptop, '2026-10-01', '212.44', 'Sold the old tablet']] as [$goal, $date, $amount, $memo]) {
        $service->addEntry($goal, $date, Money::of($amount), $memo);
    }

    echo json_encode(['fund' => $fund->id, 'trip' => $trip->id, 'car' => $car->id, 'laptop' => $laptop->id], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'plan-essentials') {
    // Keep 0.4: the suggested essential categories saved.
    $gauge = app(Gauge::class);
    $gauge->saveEssentials($gauge->suggestedIds());
    exit(0);
}

if ($command === 'plan-cash-flow') {
    // Keep 0.4: Wallet cash's $25.00 cushion with its warning on; a one-time item; the next
    // Spotify skipped. Prints an overdue item's id and date (one not seen within the last 45
    // days), if there is one, and the one-time item's id.
    $wallet = Account::query()->where('name', 'Wallet cash')->firstOrFail();
    app(CashFlow::class)->saveAccount($wallet, null, Money::of('25'), true);
    $checking = Account::query()->where('name', 'Everyday Checking')->firstOrFail();
    $today = DateOnly::today();
    $once = app(PlannedItems::class)->add(['date' => $today->addDays(18)->format('Y-m-d'), 'account_id' => $checking->id, 'amount' => Money::of('-212'), 'name' => 'Car registration', 'category_id' => null]);
    $spotify = RecurringItem::query()->where('name', 'Spotify')->first();

    if ($spotify !== null && $spotify->next_date !== null && $spotify->next_date->greaterThan($today)) {
        app(RecurringService::class)->skip($spotify, $spotify->next_date);
    }

    $overdue = null;

    foreach (app(RecurringService::class)->notSeenYet($today) as $entry) {
        if ($entry['date']->diffInDays($today) <= 45) {
            $overdue = ['item' => $entry['item']->id, 'date' => $entry['date']->format('Y-m-d')];
            break;
        }
    }

    $card = app(CashFlow::class)->withoutPaymentItem($today->format('Y-m-d'))[0]['account'] ?? null;

    echo json_encode(['once' => $once->id, 'overdue' => $overdue, 'wallet' => $wallet->id, 'card' => $card?->id], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'budget-mode' && in_array($argv[2] ?? '', ['classic', 'envelope'], true)) {
    app(HouseholdSettings::class)->setBudgetMode($argv[2]);
    exit(0);
}

fwrite(STDERR, "Usage: php tests/browser/helper.php custom-cookie <json> | add-person <name> <email> | ids | budget-mode <classic|envelope> | reconcile | plan-goals | plan-essentials | plan-cash-flow\n");
exit(2);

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
 *   php tests/browser/helper.php taxes
 *   php tests/browser/helper.php tax-documents
 *       Keep's own (0.6): with the sample loaded, tax tags through Keep's services:
 *       four starter tags, three categories' suggestions and a rule applied to the past,
 *       a transaction with two tags, a split with its tag on line 1, a gift moved to
 *       another tax year, and a waiting file whose review shows the Tax tag column.
 *       Prints the ids as JSON.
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
 *
 *   php tests/browser/helper.php plan-home <on|off>
 *       Keep's own (0.4, step 11): Wallet cash's cushion raised to $1,000.00 (on), so
 *       Home has the low-balance warning line beside the gauge's, or back to $25.00
 *       (off). Prints the accounts cash flow warns about, as JSON.
 *
 *   php tests/browser/helper.php plan-debt <some|all|kept>
 *       Keep's own (0.4, step 9): with the sample loaded, the debts' terms (the two cards,
 *       then the car loan too), then a plan kept and tracked from the end of the month
 *       before last and two plans kept from snapshots (never paid off; minimums above the
 *       monthly amount). Prints the ids as JSON.
 *
 *   php tests/browser/helper.php passphrase <on|off>
 *       Keep's own (0.7, step 5): the documents passphrase in ANVIL_BROWSER_PASSPHRASE turned on, with
 *       a backup from before it in the backups folder, or off again. Turning it on prints the recovery
 *       key as JSON.
 *
 *   php tests/browser/helper.php attachments
 *       Keep's own (0.4, step 10): with the sample loaded, the fixture's three receipts
 *       attached to Costco on October 18 (made by the tests, not real documents), and ten
 *       PDFs on another transaction, the most one holds. Prints the ids as JSON.
 *
 *   php tests/browser/helper.php investments
 *       Keep's own (0.5, step 13): with the sample loaded, the 0.5 fixture's investments
 *       (tests/Support/HouseholdInvest) on top, as the suite adds them: the four investment
 *       accounts, the HSA changed to Retirement, the securities, every activity through
 *       Keep's own path with its cash, the month-end prices, and the brokerage's positions
 *       file kept for its check; then files waiting at each import step (an activity file's
 *       columns and its review, a price file's columns, a positions file's preview). Prints
 *       the ids as JSON.
 */

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\KeySource;
use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Attachments\AttachmentService;
use App\Imports\Csv\CsvReader;
use App\Imports\PendingImports;
use App\Invest\ActivityFiles\ActivityFileGuesser;
use App\Invest\ActivityFiles\ActivityMapping;
use App\Invest\PriceFiles\PositionsChecks;
use App\Invest\PriceFiles\PositionsFile;
use App\Invest\PriceFiles\PriceFileColumns;
use App\Invest\Prices;
use App\Invest\SymbolsOnDays;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\DebtPlan;
use App\Models\DebtPlanDebt;
use App\Models\Goal;
use App\Models\HouseholdPerson;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Currency;
use App\Money\Money;
use App\Money\Price;
use App\People\People;
use App\People\Role;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Debt\InterestMethod;
use App\Plan\Debt\MinimumRule;
use App\Plan\Debt\Planner;
use App\Plan\Debt\Terms;
use App\Plan\Gauge\Gauge;
use App\Plan\Goals\GoalService;
use App\Reconcile\ReconciliationService;
use App\Recurring\RecurringService;
use App\Rules\RuleService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Taxes\DocumentService;
use App\Taxes\ManualItemService;
use App\Taxes\PackageMaker;
use App\Taxes\PaymentService;
use App\Taxes\TagService;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use App\Vault\DerivationTurn;
use App\Vault\Passphrase;
use App\Vault\PassphraseCheck;
use App\Vault\RecoveryKey;
use App\Vault\Vault;
use App\Vault\VaultKeys;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\InvestFixture;
use Tests\Support\MakesReceipts;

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

    $id = DB::table('users')->insertGetId([
        'name' => $argv[2],
        'email' => $argv[3],
        'password' => Hash::make($password),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    // Someone who may use Keep has a role (0.7): a member here.
    DB::table('household_people')->insert(['user_id' => $id, 'role' => 'member', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    exit(0);
}

if ($command === 'people') {
    // Keep 0.7: the household's people for Settings › People, the Whose choice and what a viewer sees.
    $password = (string) getenv('ANVIL_BROWSER_PASSWORD');
    $people = app(People::class);
    $owner = User::query()->orderBy('id')->firstOrFail();
    Auth::setUser($owner);
    $make = static function (string $name, string $signIn, Role $role) use ($people, $password): HouseholdPerson {
        [$person] = $people->add($name, $signIn, $role);
        $person->user->forceFill(['password' => Hash::make($password)])->save();
        $person->forceFill(['must_choose_password' => false, 'code_expires_at' => null])->save();

        return $person;
    };
    $luis = $make('Luis Moreno', 'luis', Role::Member);
    $sam = $make('Sam Moreno', 'sam', Role::Viewer);
    $elena = $make('Elena Moreno', 'elena', Role::Viewer);
    $people->turnOff($elena);
    [$noor, $code] = $people->add('Noor Haddad', 'noor', Role::Member);
    [$again] = $people->add('Priya Sandoval-Whitcombe', 'priya', Role::Viewer);

    // Whose: one account each for Dana and Luis; and a day of Luis's own work, one entry by a rule.
    $accounts = app(AccountService::class);
    $accounts->update(Account::query()->where('name', 'Everyday Cash Mastercard')->firstOrFail(), ['owner_user_id' => $owner->id]);
    Auth::setUser($luis->user);
    $wallet = Account::query()->where('name', 'Wallet cash')->firstOrFail();
    $accounts->update($wallet, ['owner_user_id' => $luis->user_id]);
    $first = Transaction::query()->where('account_id', $wallet->id)->orderByDesc('date')->firstOrFail();
    app(TransactionService::class)->edit($first, ['memo' => 'For the school lunch']);

    echo json_encode(['luis' => $luis->id, 'luisUser' => $luis->user_id, 'samUser' => $sam->user_id, 'elena' => $elena->id, 'noor' => $noor->id, 'priya' => $again->id, 'wallet' => $wallet->id, 'code' => $code->plain()], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'code-ran-out' && isset($argv[2])) {
    HouseholdPerson::query()->whereKey((int) $argv[2])->update(['code_expires_at' => CarbonImmutable::now('UTC')->subHours(3)]);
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

if ($command === 'plan-home' && in_array($argv[2] ?? '', ['on', 'off'], true)) {
    // Keep 0.4, step 11: a cushion above what Wallet cash holds, so the warning is on Home.
    $cashFlow = app(CashFlow::class);
    $wallet = Account::query()->where('name', 'Wallet cash')->firstOrFail();
    $cashFlow->saveAccount($wallet, null, Money::of($argv[2] === 'on' ? '1000' : '25'), true);
    $projection = $cashFlow->project(DateOnly::today()->format('Y-m-d'), $cashFlow->defaultHorizon(), $cashFlow->defaultEveryday());

    echo json_encode(['warned' => array_map(static fn ($p): string => $p->account->name, $projection->warnings())], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'plan-debt' && in_array($argv[2] ?? '', ['some', 'all', 'kept'], true)) {
    // Keep 0.4: the debt planner on the sample. "some": the fixture's terms on the two cards,
    // none on the car loan. "all": the car loan's terms too. "kept": a plan kept and tracked,
    // started at the end of the month before last (so one month has ended), and two plans
    // kept from snapshots the sample never reaches on its own, set aside: the Travel Rewards
    // Visa alone at a fixed $20.00 (never paid off), and the car loan alone on a store card's
    // promotion ending (minimums above the monthly amount). Prints ids as JSON.
    $planner = app(Planner::class);
    $account = static fn (string $name): Account => Account::query()->where('name', $name)->firstOrFail();
    $visa = $account('Travel Rewards Visa');
    $mc = $account('Everyday Cash Mastercard');
    $car = $account('Car loan');

    if ($argv[2] === 'some' || $argv[2] === 'all') {
        $planner->saveTerms($visa, new Terms(22990, InterestMethod::Daily, MinimumRule::Percent, minimumPercentMilli: 2000, minimumFloor: Money::of('35'), dueDay: 21));
        $planner->saveTerms($mc, new Terms(27490, InterestMethod::Daily, MinimumRule::Fixed, minimumAmount: Money::of('40'), dueDay: 2));

        if ($argv[2] === 'all') {
            $planner->saveTerms($car, new Terms(6490, InterestMethod::Monthly, MinimumRule::Fixed, minimumAmount: Money::of('389.47'), dueDay: 14));
        }

        echo json_encode(['visa' => $visa->id, 'mc' => $mc->id, 'car' => $car->id], JSON_THROW_ON_ERROR);
        exit(0);
    }

    $today = DateOnly::today();
    $snapshot = static function (Account $account, int $owed, int $extra, Terms $terms) use ($planner): int {
        $plan = DebtPlan::query()->create(['name' => 'Snowball from '.DateOnly::today()->format('F j, Y'), 'strategy' => 'snowball', 'extra_minor' => $extra, 'budget_minor' => 0, 'starts_on' => DateOnly::today()->format('Y-m-d'), 'status' => DebtPlan::ARCHIVED]);
        DebtPlanDebt::query()->create(['debt_plan_id' => $plan->id, 'account_id' => $account->id, 'position' => 1, 'start_balance_minor' => $owed, ...$terms->columns()]);
        $plan->budget_minor = $planner->scheduleOf($plan)->budget->minor();
        $plan->save();

        return $plan->id;
    };
    $never = $snapshot($visa, 128457, 0, new Terms(22990, InterestMethod::Daily, MinimumRule::Fixed, minimumAmount: Money::of('20'), dueDay: 21));
    $promoEnds = $today->addMonths(5)->endOfMonth()->format('Y-m-d');
    $over = $snapshot($car, 240000, 3000, new Terms(26990, InterestMethod::Daily, MinimumRule::PercentPlusInterest, promoAprMilli: 0, promoUntil: $promoEnds, rateCanChange: true, minimumPercentMilli: 1000, minimumFloor: Money::of('30'), dueDay: 25));
    $start = $today->startOfMonth()->subMonths(1)->subDay()->format('Y-m-d');
    $tracked = $planner->keep($planner->draft(['shown' => 1, 'starts_on' => $start, 'extra' => '100.00', 'debts' => [$visa->id, $mc->id, $car->id]], $today->format('Y-m-d')));

    echo json_encode(['tracked' => $tracked->id, 'never' => $never, 'over' => $over], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'attachments') {
    // Keep 0.4: the fixture's three receipts (a JPEG with GPS data, a PNG, a PDF; made by the
    // tests' own MakesReceipts, never real documents) attached to Costco on October 18, by the
    // owner; and ten PDFs on Trader Joe's on October 2, the most one transaction holds.
    // Prints the ids as JSON.
    auth()->setUser(User::query()->orderBy('id')->firstOrFail());
    $receipts = new class
    {
        use MakesReceipts;

        public function attach(Transaction $transaction): array
        {
            return $this->attachTheThreeReceipts($transaction);
        }

        public function pdf(string $line): string
        {
            return $this->receiptPdf($line);
        }
    };
    $costco = Transaction::query()->where('payee', 'Costco')->where('date', '2026-10-18')->firstOrFail();
    $full = Transaction::query()->where('payee', 'Trader Joe S')->where('date', '2026-10-02')->firstOrFail();
    $three = $receipts->attach($costco);

    for ($i = 1; $i <= AttachmentService::MAX_PER_TRANSACTION; $i++) {
        app(AttachmentService::class)->add($full, "statement-page-{$i}.pdf", $receipts->pdf("Made-up statement, page {$i}"));
    }

    echo json_encode(['costco' => $costco->id, 'pdf' => $three['pdf']->id, 'jpeg' => $three['jpeg']->id, 'full' => $full->id, 'import' => $costco->import_id], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'investments') {
    // Keep 0.5: the fixture's investments on the sample, as NetWorthWithInvestmentsTest adds them
    // on the household: new accounts through AccountService, the HSA changed to Retirement with
    // its tick, every activity through ActivityService (InvestFixture::addThroughKeep), the
    // prices of the fixture's price file by the symbol on their day, and the positions file
    // of Harborview Brokerage on Oct 31, 2026 kept for its check (Home's and Holdings' warning).
    $owner = User::query()->orderBy('id')->firstOrFail();
    auth()->setUser($owner);
    $invest = InvestFixture::invest();
    $accounts = ['hsa' => Account::query()->where('name', 'Health savings (HSA)')->firstOrFail()->id];
    foreach ($invest['new_accounts'] as $a) {
        $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
    }
    foreach ($invest['changed_accounts'] as $a) {
        app(AccountService::class)->update(Account::query()->findOrFail($accounts[$a['key']]), ['kind' => AccountKind::from($a['kind']), 'tax_advantaged' => $a['tax_advantaged']]);
    }
    $ids = ['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)];
    $made = InvestFixture::addThroughKeep($ids);
    $symbols = new SymbolsOnDays;
    foreach (InvestFixture::priceRows() as [$date, $symbol, $price]) {
        $id = $symbols->find($symbol, $date);
        if ($id !== null) {
            app(Prices::class)->add($id, $date, Price::of($price));
        }
    }

    $samples = __DIR__.'/../Support/HouseholdInvest/samples/';
    $positionsBytes = (string) file_get_contents($samples.'brokerage-positions.csv');
    $positionsCsv = (new CsvReader)->read($positionsBytes);
    $positionsColumns = new PriceFileColumns(PriceFileColumns::POSITIONS, $positionsCsv->columnNames(), true, 'Symbol', price: 'Price', quantity: 'Quantity', value: 'Market Value');
    app(PositionsChecks::class)->remember($accounts['brk'], 'brokerage-positions.csv', PositionsFile::read($positionsCsv, $positionsColumns, $accounts['brk'], '2026-10-31'));

    // Files waiting at each step of the two imports, as the upload leaves them.
    $activity = new PendingImports('pending-activity');
    $activityBytes = (string) file_get_contents($samples.'brokerage-activity.csv');
    $map = $activity->put('brokerage-activity.csv', $activityBytes, $accounts['brk'], $owner->id);
    $review = $activity->put('brokerage-activity.csv', $activityBytes, $accounts['brk'], $owner->id);
    $csv = (new CsvReader)->read($activityBytes);
    $guess = app(ActivityFileGuesser::class)->guess($csv, AccountKind::Brokerage, Currency::current()->code);
    $mapping = new ActivityMapping($csv->columnNames(), $csv->headerRow() !== null, $guess['columns'], $guess['date_format'], $guess['decimal_mark'], $guess['sign'], $guess['actions']);
    $activity->choose($activity->find($review, $owner->id), ['mapping' => $mapping->toArray(), 'remember' => false, 'remembered' => false]);

    $prices = new PendingImports('pending-prices');
    $columns = $prices->put('prices.csv', (string) file_get_contents($samples.'prices.csv'), null, $owner->id);
    $prices->choose($prices->find($columns, $owner->id), ['kind' => PriceFileColumns::PRICES, 'date' => null]);
    $preview = $prices->put('brokerage-positions.csv', $positionsBytes, $accounts['brk'], $owner->id);
    $prices->choose($prices->find($preview, $owner->id), ['kind' => PriceFileColumns::POSITIONS, 'date' => '2026-10-31']);
    $prices->choose($prices->find($preview, $owner->id), ['columns' => $positionsColumns->toArray(), 'remember' => false, 'remembered' => false]);

    $sale = $made[collect($invest['activities'])->firstWhere('picks', '!=', null)['id']];
    echo json_encode([
        'brokerage' => $accounts['brk'], 'wallet' => $accounts['wal'], 'exchange' => $accounts['exch'],
        'qrtz' => $ids['securities']['QRTZ'], 'mwidx' => $ids['securities']['MWIDX'], 'btc' => $ids['securities']['BTC'],
        'sale' => $sale,
        'buy' => $made[collect($invest['activities'])->firstWhere('kind', 'buy')['id']],
        'price' => (int) DB::table('security_prices')->where('security_id', $ids['securities']['QRTZ'])->orderByDesc('date')->value('id'),
        'map' => $map, 'review' => $review, 'columns' => $columns, 'preview' => $preview,
    ], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'budget-mode' && in_array($argv[2] ?? '', ['classic', 'envelope'], true)) {
    app(HouseholdSettings::class)->setBudgetMode($argv[2]);
    exit(0);
}

// Keep 0.6: tax tags on the sample, through Keep's own services, so every Taxes page and every
// tag control is seen with content: four starter tags, two categories' suggestions applied to the
// past, a rule that adds a tag applied to the past, a transaction with two tags, a split with its
// tag on one line, a gift moved to another tax year with its reason, and a file waiting for review
// whose rows get a tag by rule, by category and none.
if ($command === 'taxes') {
    $tags = app(TagService::class);
    $tags->addStarters(['Medical and dental', 'Charitable giving', 'Childcare', 'Withholding: federal']);
    $tag = static fn (string $name): TaxTag => TaxTag::query()->where('name', $name)->firstOrFail();
    $category = static function (string $label): Category {
        [$group, $name] = explode(' › ', $label);

        return Category::query()->where('name', $name)->whereHas('group', fn ($q) => $q->where('name', $group))->firstOrFail();
    };
    $medical = $tag('Medical and dental');
    $giving = $tag('Charitable giving');
    $doctor = $category('Health › Doctor');

    foreach (['Health › Doctor' => $medical, 'Giving › Donations' => $giving, 'Kids › Childcare' => $tag('Childcare')] as $label => $suggested) {
        $tags->suggest($category($label), $suggested);
        $tags->applyCategoryPast($category($label)->refresh());
    }

    $rule = app(RuleService::class)->add(['name' => 'Walgreens is medical', 'match_field' => Rule::BANK, 'match_op' => Rule::CONTAINS, 'match_text' => 'WALGREENS', 'tax_tag_id' => $medical->id]);
    app(RuleService::class)->applyToPast($rule);

    $walgreens = Transaction::query()->where('bank_text', 'like', 'WALGREENS%')->whereNull('transfer_peer_id')->whereDoesntHave('splits')->where('amount_minor', '<=', -1000)->orderByDesc('date')->get();
    $two = $walgreens[0];
    $tags->choose($two, [$medical->id, $giving->id]);
    $split = $walgreens[1];
    $half = intdiv($split->amount_minor, 2);
    app(SplitService::class)->split($split, [
        new SplitLine($category('Health › Pharmacy')->id, Money::ofMinor($half), 'Prescription'),
        new SplitLine($category('Shopping › Household')->id, Money::ofMinor($split->amount_minor - $half), 'Household things'),
    ], tagLines: [$medical->id => [1]]);

    $gift = Transaction::query()->whereIn('id', TaxTagLink::query()->where('tax_tag_id', $giving->id)->whereNotNull('transaction_id')->select('transaction_id'))
        ->orderBy('date')->first();
    if ($gift !== null) {
        $from = (int) $gift->date->format('Y');
        $tags->moveYear($gift, $from === 2025 ? 2026 : $from - 1, 'Given for the year after: the receipt is dated in January');
    }

    $checking = Account::query()->where('name', 'Everyday Checking')->firstOrFail();
    $owner = (int) DB::table('users')->orderBy('id')->value('id');
    $ofx = static function (array $rows): string {
        $lines = '';
        foreach ($rows as [$date, $amount, $text, $id]) {
            $lines .= '<STMTTRN><TRNTYPE>'.(str_starts_with($amount, '-') ? 'DEBIT' : 'CREDIT').'</TRNTYPE><DTPOSTED>'.str_replace('-', '', $date).'120000</DTPOSTED><TRNAMT>'.$amount.'</TRNAMT><FITID>'.$id.'</FITID><NAME>'.htmlspecialchars($text, ENT_XML1).'</NAME></STMTTRN>'."\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<?OFX OFXHEADER="200" VERSION="220" SECURITY="NONE" OLDFILEUID="NONE" NEWFILEUID="NONE"?>'."\n"
            .'<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS><DTSERVER>20261201</DTSERVER><LANGUAGE>ENG</LANGUAGE></SONRS></SIGNONMSGSRSV1>'."\n"
            .'<BANKMSGSRSV1><STMTTRNRS><TRNUID>0</TRNUID><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS><STMTRS><CURDEF>USD</CURDEF>'
            .'<BANKACCTFROM><BANKID>999000111</BANKID><ACCTID>0000-4242-0099</ACCTID><ACCTTYPE>CHECKING</ACCTTYPE></BANKACCTFROM>'."\n"
            .'<BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>'."\n".$lines
            .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'."\n";
    };
    $review = app(PendingImports::class)->put('checking-november.ofx', $ofx([
        ['2026-11-05', '-18.40', 'WALGREENS #3321 OAKLAND CA', 'TX1'],
        ['2026-11-09', '-30.00', 'KAISER PERMANENTE COPAY OAKLAND CA', 'TX2'],
        ['2026-11-12', '-6.75', 'BLUE BOTTLE COFFEE', 'TX3'],
    ]), $checking->id, $owner);

    // Keep 0.6, step 8: payments and withholding, a target, a gift not in money, so the Payments tab,
    // its forms, Medical, Charitable giving, Money in and Gains are seen with content. A 2026 paycheck
    // split with its two withholding lines tagged; a payment recorded from the transaction that paid
    // it; another tagged as an estimated payment but not recorded; a target; withholding typed from a
    // statement; 2027's periods copied from 2026, waiting to be recorded; a gift not in money.
    $tags->addStarters(['Withholding: state', 'Estimated payment: federal']);
    $fed = $tag('Withholding: federal');
    $state = $tag('Withholding: state');
    $estimated = $tag('Estimated payment: federal');
    $plain = static fn () => Transaction::query()->whereNull('transfer_peer_id')->whereNull('investment_activity_id')->whereDoesntHave('splits')->whereDoesntHave('tagLinks')
        ->where('account_id', $checking->id)->whereBetween('date', ['2026-01-01', '2026-12-31']);
    $paycheck = $plain()->where('amount_minor', '>', 0)->orderByDesc('amount_minor')->orderByDesc('date')->firstOrFail();
    app(SplitService::class)->split($paycheck, [
        new SplitLine($paycheck->category_id, Money::ofMinor($paycheck->amount_minor + 90000), 'Gross pay'),
        new SplitLine(null, Money::ofMinor(-60000), 'Federal income tax withheld'),
        new SplitLine(null, Money::ofMinor(-30000), 'State income tax withheld'),
    ], tagLines: [$fed->id => [2], $state->id => [3]]);
    $paid = $plain()->where('amount_minor', '<', -5000)->orderByDesc('date')->firstOrFail();
    $tags->choose($paid, [$estimated->id]);
    $payments = app(PaymentService::class);
    $payment = $payments->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => '4th quarter', 'due_on' => '2027-01-15',
        'paid_on' => $paid->date->format('Y-m-d'), 'amount' => $paid->amount()->negated(), 'note' => 'Paid early'], $paid);
    $payments->record(['tax_year' => 2026, 'paid_to' => 'Federal', 'kind' => TaxPayment::ESTIMATED, 'period' => '3rd quarter', 'due_on' => '2026-09-15', 'paid_on' => '2026-09-14', 'amount' => Money::of('400.00')]);
    $unrecorded = $plain()->where('amount_minor', '<', -5000)->where('id', '!=', $paid->id)->orderByDesc('date')->firstOrFail();
    $tags->choose($unrecorded, [$estimated->id]);
    $payments->setTarget(2026, 'Federal', Money::of('2500.00'), 'From my preparer');
    $statement = $payments->record(['tax_year' => 2026, 'paid_to' => 'State', 'kind' => TaxPayment::OTHER, 'amount' => Money::of('210.00'), 'from_statement' => true, 'note' => 'From the wage statement, box 17']);
    $payments->copyPeriods(2027);
    $waiting = TaxPayment::query()->where('tax_year', 2027)->orderBy('id')->firstOrFail();
    $item = app(ManualItemService::class)->add(['tax_year' => 2026, 'tag' => $giving, 'date' => '2026-09-12', 'recipient' => 'Clothing Closet', 'description' => 'Two bags of clothing', 'amount' => Money::of('85.00')]);

    echo json_encode([
        'medical' => $medical->id,
        'giving' => $giving->id,
        'doctor' => $doctor->id,
        'rule' => $rule->id,
        'two' => $two->id,
        'split' => $split->id,
        'review' => $review,
        'movedFrom' => $gift === null ? null : (int) $gift->date->format('Y'),
        'paycheck' => $paycheck->id,
        'paid' => $paid->id,
        'payment' => $payment->id,
        'unrecorded' => $unrecorded->id,
        'statement' => $statement->id,
        'waiting' => $waiting->id,
        'item' => $item->id,
        'checking' => $checking->id,
    ], JSON_THROW_ON_ERROR);
    exit(0);
}

// Keep 0.6, steps 7 and 9: the vault and the package, after `taxes`, so Taxes › Documents, a
// document's page, Charitable giving's document marks, the Year tab's Documents and Package
// sections and Taxes › Package are seen with content. Synthetic PDFs only (one line of text each),
// never a real document: two for 2026 linked to a tag and a transaction, one copied for 2027 and
// waiting for its file, one removed, and one whose stored file is then damaged so its page shows
// "can't be opened"; a package made for 2026 and an item tagged after it, so "changed since" shows.
if ($command === 'tax-documents') {
    $pdf = static function (string $title): string {
        $text = 'BT /F1 11 Tf 72 720 Td (SYNTHETIC TEST DOCUMENT - '.$title.') Tj ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($text)." >>\nstream\n".$text."\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    };
    $documents = app(DocumentService::class);
    $medical = TaxTag::query()->where('name', 'Medical and dental')->firstOrFail();
    $giving = TaxTag::query()->where('name', 'Charitable giving')->firstOrFail();
    $gift = Transaction::query()->whereIn('id', TaxTagLink::query()->where('tax_tag_id', $giving->id)->whereNotNull('transaction_id')->select('transaction_id'))
        ->whereBetween('date', ['2026-01-01', '2026-12-31'])->orderBy('date')->first();
    $receipt = $documents->add(['tax_year' => 2026, 'title' => 'Donation receipt', 'kind' => 'receipt', 'from' => 'Food Bank', 'received_on' => '2026-12-20', 'note' => 'Synthetic, for the browser check'], 'receipt.pdf', $pdf('Donation receipt'));
    $documents->link($receipt, $gift === null ? [] : [$gift->id], [$giving->id]);
    $statement = $documents->add(['tax_year' => 2026, 'title' => 'Pharmacy statement', 'kind' => 'receipt', 'from' => 'Pharmacy', 'received_on' => '2026-12-28', 'note' => null], 'pharmacy.pdf', $pdf('Pharmacy statement'));
    $documents->link($statement, [], [$medical->id]);
    $gone = $documents->add(['tax_year' => 2026, 'title' => 'An older copy', 'kind' => 'receipt', 'from' => 'Pharmacy', 'received_on' => '2026-12-01', 'note' => null], 'older.pdf', $pdf('An older copy'));
    $documents->remove($gone);
    $documents->copyLastYear(2027);
    $waiting = TaxDocument::query()->where('tax_year', 2027)->whereNull('stored_file_id')->orderBy('id')->firstOrFail();
    $package = app(PackageMaker::class)->make(2026, ['tags', 'charitable', 'medical', 'payments', 'gains', 'income'], false, User::query()->orderBy('id')->firstOrFail());
    unset($package);
    $kaiser = Transaction::query()->whereNull('transfer_peer_id')->whereDoesntHave('splits')->whereDoesntHave('tagLinks')
        ->whereBetween('date', ['2026-01-01', '2026-12-31'])->where('amount_minor', '<', 0)->orderBy('date')->firstOrFail();
    app(TagService::class)->choose($kaiser, [$medical->id]);
    $damaged = $documents->add(['tax_year' => 2026, 'title' => 'A damaged copy', 'kind' => 'receipt', 'from' => 'Pharmacy', 'received_on' => '2026-12-02', 'note' => null], 'damaged.pdf', $pdf('A damaged copy'));
    $path = Vault::store()->path($damaged->storedFile->encrypted_sha256);
    $bytes = (string) file_get_contents($path);
    $bytes[40] = chr(ord($bytes[40]) ^ 1);
    file_put_contents($path, $bytes);
    // One whose file is gone from the data folder (found on every view), and one attachment on a
    // transaction damaged in place (found by "Check the files", and named on Settings › Backups).
    $missing = $documents->add(['tax_year' => 2026, 'title' => 'A missing copy', 'kind' => 'receipt', 'from' => 'Pharmacy', 'received_on' => '2026-12-03', 'note' => null], 'missing.pdf', $pdf('A missing copy'));
    unlink(Vault::store()->path($missing->storedFile->encrypted_sha256));
    $attached = Attachment::query()->whereNotNull('stored_file_id')->orderBy('id')->first();
    if ($attached !== null) {
        $path = Vault::store()->path((string) StoredFile::query()->whereKey($attached->stored_file_id)->value('encrypted_sha256'));
        $bytes = (string) file_get_contents($path);
        $bytes[40] = chr(ord($bytes[40]) ^ 1);
        file_put_contents($path, $bytes);
    }

    echo json_encode(['missing' => $missing->id, 'receipt' => $receipt->id, 'statement' => $statement->id, 'gone' => $gone->id, 'waiting' => $waiting->id, 'damaged' => $damaged->id, 'gift' => $gift?->id], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'passphrase' && in_array($argv[2] ?? null, ['on', 'off'], true)) {
    // Keep 0.7: the documents passphrase on, with a backup from before it (a name in the folder is all the
    // page reads), or off again with that file gone. The passphrase is ANVIL_BROWSER_PASSPHRASE.
    $owner = User::query()->orderBy('id')->firstOrFail();
    $phrase = (string) getenv('ANVIL_BROWSER_PASSPHRASE');
    $older = app(BackupStore::class)->path().DIRECTORY_SEPARATOR.BackupFormat::fileName(CarbonImmutable::parse('2026-01-15 02:30:00', 'UTC'));

    if ($argv[2] === 'on') {
        $recovery = RecoveryKey::make();
        app(Passphrase::class)->turnOn($owner, app(DerivationTurn::class)->forNew($phrase), $recovery);
        file_put_contents($older, 'Not a backup: a name for the page to list.');
        if (! app(KeySource::class)->isSet()) {
            BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath());
        }
        echo json_encode(['recovery' => $recovery->text()], JSON_THROW_ON_ERROR);
    } else {
        app(VaultKeys::class)->unlockWith(app(PassphraseCheck::class)->byPassphrase($owner, null, $phrase));
        app(Passphrase::class)->turnOff($owner);
        unlink($older);
    }
    exit(0);
}

fwrite(STDERR, "Usage: php tests/browser/helper.php custom-cookie <json> | add-person <name> <email> | ids | budget-mode <classic|envelope> | reconcile | plan-goals | plan-essentials | plan-cash-flow | plan-home <on|off> | plan-debt <some|all|kept> | attachments | investments | taxes | tax-documents | people | code-ran-out <id> | passphrase <on|off>\n");
exit(2);

<?php

/*
|--------------------------------------------------------------------------
| The second writer of the two-process tests
|--------------------------------------------------------------------------
|
| Started by Tests\Support\StartsASecondWriter as a process of its own, as a
| second person's request would be: its own PHP, its own application and its
| own database connection to the test's database (the connection's values come
| from the environment, as the test's own do).
|
| It takes one argument, a JSON object: what to do ("do"), the moment the
| clock stands at ("now", UTC), the signed-in person's id ("user"), and what
| the action needs. What it changes is read before READY, as a page's address
| names a transaction before the save begins; so the copy it holds is the one
| from before the first writer finished.
|
| It prints READY on a line of its own, does the one thing through Keep's own
| service, and prints one line of JSON: whether it went through ("ok"), what
| was written ("result"), the words Keep refused it in ("refused"), any other
| error with its class, message and the database's own error number ("error"),
| whether Keep answers that error with its page for a save that could not take
| its turn ("turn_missed"), how long the service call took ("waited_ms"), and
| the transaction level it was left at. It exits 0 whenever it could answer.
|
| "lock_wait" sets how many seconds this connection, and no other, waits for a
| lock, for the test in which the wait runs out.
|
| Nothing in Keep uses this file.
|
*/

use Anvil\Platform\Backup\KdfParams;
use App\Accounts\AccountService;
use App\Categories\CategoryService;
use App\Imports\ImportService;
use App\Invest\ActivityPreview;
use App\Invest\ActivityService;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportRow;
use App\Models\PlannedItem;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Money;
use App\Plan\CashFlow\CashFlow;
use App\Plan\CashFlow\PlannedItems;
use App\Plan\Debt\Planner;
use App\Plan\Debt\StatementBalance;
use App\Reconcile\ReconciliationService;
use App\Support\KeepException;
use App\Support\TurnMissed;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use App\Vault\DerivationTurn;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$order = json_decode((string) ($argv[1] ?? ''), true);

if (! is_array($order) || ! is_string($order['do'] ?? null)) {
    fwrite(STDERR, "second-writer.php takes one argument: a JSON object with \"do\".\n");

    exit(2);
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (is_string($order['now'] ?? null)) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse($order['now'], 'UTC'));
}

// The database answers before READY is said, so the wait measured below is the save's own.
$engine = DB::connection()->getDriverName();
DB::select('select 1');

if (is_int($order['lock_wait'] ?? null)) {
    DB::statement('set session innodb_lock_wait_timeout = '.$order['lock_wait']);
}

if (is_int($order['user'] ?? null)) {
    auth()->setUser(User::query()->findOrFail($order['user']));
}

$transaction = isset($order['transaction']) ? Transaction::query()->findOrFail($order['transaction']) : null;
$account = isset($order['account']) ? Account::query()->findOrFail($order['account']) : null;
$row = isset($order['row']) ? ImportRow::query()->with(['import', 'account'])->findOrFail($order['row']) : null;
$reconciliation = isset($order['reconciliation']) ? Reconciliation::query()->with('account')->findOrFail($order['reconciliation']) : null;
$category = isset($order['category']) ? Category::query()->with('group')->findOrFail($order['category']) : null;
$planned = isset($order['planned']) ? PlannedItem::query()->findOrFail($order['planned']) : null;
$draft = isset($order['draft']) ? app(Planner::class)->draft($order['draft'], $order['today']) : null;

fwrite(STDOUT, "READY\n");
fflush(STDOUT);

$started = hrtime(true);

try {
    $result = match ($order['do']) {
        'ping' => ['engine' => $engine],
        'add_activity' => ['id' => app(ActivityService::class)->add($order['fields'])],
        'preview_activity' => app(ActivityPreview::class)->run(static fn (): int => app(ActivityService::class)->add($order['fields'])),
        'keep_row' => ['id' => app(ImportService::class)->keepAfterAll($row)->id],
        'edit_amount' => ['amount' => app(TransactionService::class)->edit($transaction, ['amount' => Money::of($order['amount'])])->amount_minor],
        'split' => ['id' => app(SplitService::class)->split($transaction, array_map(static fn (array $line): SplitLine => new SplitLine($line[0], Money::of($line[1])), $order['lines']))->id],
        'start_reconciliation' => ['id' => app(ReconciliationService::class)->start($account, $order['date'], Money::of($order['closing']))->id],
        'save_ticks' => app(ReconciliationService::class)->saveTicks($reconciliation, $order['ids']),
        'finish_reconciliation' => ['state' => app(ReconciliationService::class)->finish($reconciliation)->state],
        'statement_balance' => ['id' => app(StatementBalance::class)->add($account, Money::of($order['owed']), $order['date'])->id],
        'rename_category' => ['name' => app(CategoryService::class)->rename($category, $order['name'])->name],
        'delete_account' => ['deleted' => (static function () use ($account): bool {
            app(AccountService::class)->delete($account);

            return true;
        })()],
        'keep_debt_plan' => ['id' => app(Planner::class)->keep($draft)->id],
        'cushion' => ['saved' => (static function () use ($account, $order): bool {
            app(CashFlow::class)->saveAccount($account, null, Money::of($order['cushion']), null);

            return true;
        })()],
        'link_planned' => ['paid_by' => app(PlannedItems::class)->link($planned, $transaction)->transaction_id],
        // Keep 0.7: one passphrase at a time (App\Vault\DerivationTurn). When the turn began and ended, by the computer's clock.
        'take_a_derivation_turn' => app(DerivationTurn::class)->run(static function (): array {
            $begun = microtime(true);
            app(DerivationTurn::class)->derive('a synthetic passphrase', random_bytes(16), KdfParams::profile(DerivationTurn::PROFILE));

            return ['begun' => $begun, 'ended' => microtime(true)];
        }),
        'keep_the_derivation_turn' => app(DerivationTurn::class)->run(static function (): array {
            fwrite(STDOUT, "HOLDING\n");
            fflush(STDOUT);
            sleep(60);

            return [];
        }),
        default => throw new InvalidArgumentException("second-writer.php does not know how to \"{$order['do']}\"."),
    };

    $answer = ['ok' => true, 'result' => $result];
} catch (KeepException $refused) {
    $answer = ['ok' => false, 'refused' => $refused->getMessage()];
} catch (Throwable $error) {
    $answer = ['ok' => false, 'error' => [
        'class' => $error::class,
        'message' => mb_substr($error->getMessage(), 0, 700),
        'database_error' => $error instanceof PDOException ? ($error->errorInfo[1] ?? null) : null,
        'turn_missed' => TurnMissed::is($error, request()),
    ]];
}

$answer['waited_ms'] = intdiv(hrtime(true) - $started, 1_000_000);
$answer['transaction_level'] = DB::transactionLevel();

fwrite(STDOUT, json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE)."\n");

exit(0);

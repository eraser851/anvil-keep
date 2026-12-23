<?php

namespace App\Providers;

use Anvil\Platform\SettingsStore;
use App\Install\CurrencyStep;
use App\People\HouseholdUserProvider;
use App\People\People;
use App\People\RecordsSignIns;
use App\Support\TurnMissed;
use App\Vault\AttachmentUpgrade;
use App\Vault\Vault;
use App\Vault\VaultKeys;
use App\Vault\VaultUnlock;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use PDO;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Keep 0.6: the vault key, once opened, is kept for the rest of the request only
        // (0.7: with the documents passphrase on, only an unlocked session's request has it at all).
        $this->app->singleton(VaultKeys::class);
        $this->app->singleton(Vault::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->useCurrencyFromSettings();
        $this->sqliteLettersAsTheOtherEngines();
        $this->encryptAttachmentsAfterTheUpgrade();
        $this->rememberWhatWasSaved();
        $this->theHouseholdsPeople();
        $this->lockTheVaultAtSignOut();
    }

    /** Keep 0.7 (plan section C, H12): signing out, by the person or because they were turned off, ends their unlock of the vault. */
    private function lockTheVaultAtSignOut(): void
    {
        Event::listen([Logout::class, CurrentDeviceLogout::class], static fn (Logout|CurrentDeviceLogout $event) => app(VaultUnlock::class)->signedOut($event));
    }

    /**
     * Keep 0.7 (plan section B): what each role may do, for the pages to ask
     * (the routes are guarded by App\Http\Middleware\RefusesByRole), the check
     * at sign-in, and sign-ins in the history.
     */
    private function theHouseholdsPeople(): void
    {
        Gate::define('change-household', static fn (Authenticatable $user): bool => app(People::class)->role($user)?->mayChange() === true);
        Gate::define('open-vault-files', static fn (Authenticatable $user): bool => app(People::class)->role($user)?->mayOpenFiles() === true);
        Gate::define('manage-household', static fn (Authenticatable $user): bool => app(People::class)->role($user)?->mayManageHousehold() === true);

        Auth::provider('household', static fn (Application $app): HouseholdUserProvider => new HouseholdUserProvider($app->make('hash'), $app->make(People::class)));
        Event::subscribe(RecordsSignIns::class);

        // The word under the signed-in person's name. The shared platform knows only "Owner"; its own
        // composer is registered after this provider has started, so this one waits to come after it.
        $this->app->booted(static function (): void {
            View::composer('anvil-ui::layouts.app', static function (ViewContract $view): void {
                $view->with('signedInRole', app(People::class)->role(auth()->user())?->label());
            });
        });
    }

    /**
     * Keep 0.6: once a request has finished a save, a later one stopped by
     * another person's save no longer says "Nothing was saved" (TurnMissed).
     */
    private function rememberWhatWasSaved(): void
    {
        Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event): void {
            if ($event->connection->transactionLevel() === 0) {
                TurnMissed::savedSomething(request());
            }
        });
    }

    /**
     * Keep 0.6 (plan section B, Z7): 0.4's attachment files are encrypted into the
     * vault as soon as 0.6's migrations have run (the updater runs them after its
     * backup), and by the scheduler every hour while any is left, so a run
     * that was stopped carries on. A failure here never fails the migration:
     * the files stay as they were, and the next run tries again.
     */
    private function encryptAttachmentsAfterTheUpgrade(): void
    {
        Event::listen(MigrationsEnded::class, static function (MigrationsEnded $event): void {
            if ($event->method !== 'up' || ! AttachmentUpgrade::ready()) {
                return;
            }

            try {
                app(AttachmentUpgrade::class)->run();
            } catch (Throwable $e) {
                Log::error('The attachments could not all be encrypted after the upgrade.', ['event' => 'vault.upgrade_failed', 'error' => $e::class]);
            }
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('keep:vault:upgrade')->hourly()->withoutOverlapping()->when(static fn (): bool => AttachmentUpgrade::ready() && app(AttachmentUpgrade::class)->pending()['files'] > 0);
        });
    }

    /**
     * SQLite's own lower() and upper() change only the letters A to Z, so a
     * search for "épicerie" missed "ÉPICERIE" there while MySQL and MariaDB
     * found it (Keep 0.3, fix A.10). On SQLite, Keep gives both functions
     * PHP's own, which know every letter. Nothing changes on the other two.
     */
    private function sqliteLettersAsTheOtherEngines(): void
    {
        $register = static function (Connection $connection): void {
            if ($connection->getDriverName() !== 'sqlite') {
                return;
            }

            try {
                $pdo = $connection->getPdo();
            } catch (Throwable) {
                // No database yet (before setup): there is nothing to search.
                return;
            }

            $deterministic = defined('Pdo\Sqlite::DETERMINISTIC') ? constant('Pdo\Sqlite::DETERMINISTIC') : PDO::SQLITE_DETERMINISTIC;

            foreach (['lower' => 'mb_strtolower', 'upper' => 'mb_strtoupper'] as $name => $change) {
                $function = static fn (mixed $value): mixed => $value === null ? null : $change((string) $value);

                method_exists($pdo, 'createFunction')
                    ? $pdo->createFunction($name, $function, 1, $deterministic)
                    : $pdo->sqliteCreateFunction($name, $function, 1, $deterministic);
            }
        };

        foreach (DB::getConnections() as $connection) {
            $register($connection);
        }

        Event::listen(ConnectionEstablished::class, static fn (ConnectionEstablished $event) => $register($event->connection));
    }

    /**
     * The currency chosen at setup (CurrencyStep, plan decision K7), from
     * settings.json in the data folder. Before setup, or for an install whose
     * settings name none, config/keep.php's (KEEP_CURRENCY, US dollars by
     * default) stays.
     */
    private function useCurrencyFromSettings(): void
    {
        $saved = (new SettingsStore)->read()['currency'] ?? null;

        if ($saved === null) {
            return;
        }

        try {
            config(['keep.currency' => (new CurrencyStep)->checkSetting($saved)]);
        } catch (InvalidArgumentException) {
            // A currency this version does not offer: the file was changed by hand. The default stays.
        }
    }
}

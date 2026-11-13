<?php

namespace App\Providers;

use Anvil\Platform\SettingsStore;
use App\Install\CurrencyStep;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->useCurrencyFromSettings();
        $this->sqliteLettersAsTheOtherEngines();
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

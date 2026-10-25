<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * For tests that need Keep's tables, on whichever engine ANVIL_TEST_DB chose
 * (sqlite, mysql or mariadb; see tests/bootstrap.php).
 *
 * Before each test it runs "migrate:fresh". On SQLite that is a new database
 * in memory each time. On MySQL and MariaDB it DROPS EVERY TABLE in the
 * database named by DB_DATABASE, so it refuses to run unless that name
 * contains "test" or ANVIL_TEST_DB_ALLOW_WIPE=1 says the database may be
 * wiped. Use a database made for the tests.
 */
trait RunsOnEngines
{
    /** Laravel runs this before each test, because of the trait's name. */
    protected function setUpRunsOnEngines(): void
    {
        $this->refuseToWipeARealDatabase();

        $output = new BufferedOutput;

        if (Artisan::call('migrate:fresh', ['--force' => true], $output) !== 0) {
            $this->fail("migrate:fresh failed on {$this->engine()}:\n".$output->fetch());
        }
    }

    /** sqlite, mysql or mariadb. */
    protected function engine(): string
    {
        return defined('ANVIL_TEST_ENGINE') ? (string) ANVIL_TEST_ENGINE : 'sqlite';
    }

    private function refuseToWipeARealDatabase(): void
    {
        if ($this->engine() === 'sqlite') {
            return;
        }

        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (str_contains(strtolower($database), 'test') || getenv('ANVIL_TEST_DB_ALLOW_WIPE') === '1') {
            return;
        }

        $this->fail(
            "These tests drop every table in the {$this->engine()} database \"{$database}\". "
            .'Use a database whose name contains "test", or set ANVIL_TEST_DB_ALLOW_WIPE=1 to say that this one may be wiped.'
        );
    }
}

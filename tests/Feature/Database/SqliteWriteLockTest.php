<?php

namespace Tests\Feature\Database;

use Anvil\Platform\Support\SqliteSafety;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PDO;
use Tests\TestCase;

/**
 * Keep 0.5, decision (bbbb): on SQLite every write transaction takes the write
 * lock when it begins (config/database.php, the sqlite connection's
 * transaction_mode of IMMEDIATE), keeping the busy timeout.
 *
 * Two separate PHP processes open the same database file with the app's own
 * sqlite connection settings (through Laravel's connection classes) and each
 * runs one transaction that reads, waits until the other has read too (or a
 * moment, at most), and then writes. In a deferred transaction both read, both
 * try to write, and one fails at once with "database is locked": the case two
 * saves at the same instant hit. Taking the lock first, the second waits its
 * turn and reads what the first wrote. The deferred run is made too, so the
 * test shows it would fail without the setting.
 *
 * Laravel uses the setting on PHP 8.4 and later only; on PHP 8.3 PDO begins a
 * deferred transaction whatever it says, so the test is skipped there.
 */
class SqliteWriteLockTest extends TestCase
{
    private const CHILD = <<<'PHP'
<?php
// One transaction that reads, waits for the other process to have read, then writes.
[, $autoload, $configFile, $mine, $other] = $argv;
require $autoload;

$capsule = new Illuminate\Database\Capsule\Manager;
$capsule->addConnection(json_decode((string) file_get_contents($configFile), true), 'default');
$db = $capsule->getConnection('default');

try {
    $db->transaction(function () use ($db, $mine, $other): void {
        $seen = $db->table('saves')->count();
        touch($mine);
        $until = microtime(true) + 1.5;
        while (! file_exists($other) && microtime(true) < $until) {
            usleep(10000);
        }
        usleep(100000);
        $db->table('saves')->insert(['seen' => $seen]);
    });
    echo 'SAVED';
} catch (Throwable $e) {
    echo 'FAILED: ', $e->getMessage();
}
PHP;

    /**
     * The app's sqlite connection on a database file in the test's folder.
     *
     * @return array<string, mixed>
     */
    private function connection(string $file, ?string $mode = null): array
    {
        $config = (array) config('database.connections.sqlite');
        $config['database'] = $file;
        $config['url'] = null;
        $config['journal_mode'] = null;

        if ($mode !== null) {
            $config['transaction_mode'] = $mode;
        }

        return SqliteSafety::settings($config);
    }

    /** @return list<array{0: string, 1: list<int>}> each process's output, and the counts each save saw */
    private function twoSavesAtOnce(?string $mode = null): array
    {
        $folder = $this->dataDirectory().'/lock-'.($mode ?? 'app');
        mkdir($folder, 0700, true);
        $file = $folder.'/keep.sqlite';
        $pdo = new PDO('sqlite:'.$file);
        $pdo->exec('create table saves (id integer primary key autoincrement, seen integer not null)');

        $config = $this->connection($file, $mode);
        // The database already has the app's journal mode, and this connection stays open, as an
        // installed Keep's database has had since its first use. Two processes that both switch a
        // brand-new file to write-ahead logging at the same instant are another matter: one is
        // refused at once with "database is locked" before any transaction begins (seen on GitHub,
        // where the two start within a moment of each other), which is not what this test is about.
        if (isset($config['journal_mode'])) {
            $pdo->query('pragma journal_mode = '.$config['journal_mode'])->fetchAll();
        }
        file_put_contents($folder.'/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        file_put_contents($folder.'/child.php', self::CHILD);

        $start = fn (string $mine, string $other) => Process::path($folder)->timeout(60)->start([
            PHP_BINARY, $folder.'/child.php', base_path('vendor/autoload.php'), $folder.'/config.json', $folder.'/'.$mine, $folder.'/'.$other,
        ]);

        $a = $start('a.ready', 'b.ready');
        $b = $start('b.ready', 'a.ready');
        $outputs = array_map(static fn (ProcessResult $r): string => trim($r->output().$r->errorOutput()), [$a->wait(), $b->wait()]);

        $seen = array_map('intval', $pdo->query('select seen from saves order by id')->fetchAll(PDO::FETCH_COLUMN));
        $pdo = null;

        return [$outputs, $seen];
    }

    public function test_the_sqlite_connection_begins_immediate_and_other_engines_have_no_such_setting(): void
    {
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
        $this->assertSame(5000, $this->connection($this->dataDirectory().'/x.sqlite')['busy_timeout'], 'the busy timeout is kept');
        $this->assertArrayNotHasKey('transaction_mode', (array) config('database.connections.mysql'));
        $this->assertArrayNotHasKey('transaction_mode', (array) config('database.connections.mariadb'));
    }

    public function test_two_saves_that_read_then_write_at_the_same_moment_both_succeed(): void
    {
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            $this->markTestSkipped('Laravel applies the sqlite transaction_mode on PHP 8.4 and later only.');
        }

        [$outputs, $seen] = $this->twoSavesAtOnce();

        $this->assertSame(['SAVED', 'SAVED'], $outputs);
        // The second waited for the first and read its row: no save is lost or refused.
        $this->assertSame([0, 1], $seen);
    }

    public function test_the_same_two_saves_in_deferred_transactions_fail_with_database_is_locked(): void
    {
        [$outputs, $seen] = $this->twoSavesAtOnce('DEFERRED');

        $this->assertContains('SAVED', $outputs);
        $failed = array_values(array_filter($outputs, static fn (string $o): bool => $o !== 'SAVED'));
        $this->assertCount(1, $failed, implode("\n", $outputs));
        $this->assertStringContainsString('database is locked', $failed[0]);
        $this->assertSame([0], $seen);
    }
}

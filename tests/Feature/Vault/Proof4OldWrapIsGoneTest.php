<?php

namespace Tests\Feature\Vault;

use Anvil\Platform\Support\SqliteSafety;
use App\Models\User;
use App\Models\VaultKey;
use App\Vault\OldWraps;
use App\Vault\Passphrase;
use App\Vault\Vault;
use App\Vault\VaultKeys;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Support\HouseholdRoles;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * KEEP_0.7_PLAN.md section E, proof 4: after the passphrase is turned on, the
 * bytes of the wrap that app.key opened are in neither the SQLite file nor its
 * write-ahead log. The database is a file in the test's own data folder, with
 * the connection Keep uses.
 */
class Proof4OldWrapIsGoneTest extends TestCase
{
    use UsesThePassphrase;

    private string $file;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('About the SQLite file. On MySQL and MariaDB Keep promises nothing here.');
        }

        $this->file = $this->dataDirectory().DIRECTORY_SEPARATOR.'keep.sqlite';
        touch($this->file);
        // The settings the platform gives a database on this computer's own disk.
        config(['anvil.sqlite.wal' => true]);
        config(['database.connections.sqlite' => SqliteSafety::settings(['database' => $this->file, 'url' => null, 'journal_mode' => null] + (array) config('database.connections.sqlite'))]);
        DB::purge('sqlite');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->owner = HouseholdRoles::make()['dana'];
        app(Vault::class)->put('a synthetic document');
    }

    protected function tearDown(): void
    {
        // On Windows an open database file can't be removed.
        if (isset($this->file)) {
            DB::purge('sqlite');
        }

        parent::tearDown();
    }

    /** Whether any of these is in the file or its log, as bytes. */
    private function isOnDisk(string ...$secrets): bool
    {
        clearstatcache();
        $bytes = file_get_contents($this->file).(is_file($this->file.'-wal') ? file_get_contents($this->file.'-wal') : '');

        foreach ($secrets as $secret) {
            foreach ([$secret, base64_encode($secret), bin2hex($secret)] as $form) {
                if (str_contains($bytes, $form)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function test_proof_4_the_old_wrap_is_in_neither_the_file_nor_its_log(): void
    {
        $this->assertSame('wal', DB::scalar('PRAGMA journal_mode'));
        $row = VaultKey::query()->sole();
        $old = $row->wrapped_key;
        $vaultKey = (string) app(VaultKeys::class)->open($row);
        $this->assertTrue($this->isOnDisk($old), 'it is there before, so this search finds it');

        $this->turnItOn($this->owner);

        $this->assertFalse($this->isOnDisk($old, (string) base64_decode($old, true)), 'the old wrap is gone');
        $this->assertFalse($this->isOnDisk($vaultKey), 'and the vault key itself was never there');
        $this->assertTrue($this->isOnDisk(VaultKey::query()->sole()->wrapped_key), 'the new one is there');
        $this->assertSame(OldWraps::ERASED, app(OldWraps::class)->state());
        $this->assertSame('ok', DB::scalar('PRAGMA integrity_check'));
        $this->assertSame(1, $this->countOfFiles());
    }

    /** Without the cleaning the old wrap stays: the proof above proves something. */
    public function test_proof_4_a_change_alone_leaves_the_old_wrap_behind(): void
    {
        $old = VaultKey::query()->sole()->wrapped_key;
        DB::table('vault_keys')->update(['wrapped_key' => strrev($old)]);
        $this->assertTrue($this->isOnDisk($old));
    }

    public function test_proof_4_a_changed_passphrase_and_a_replaced_recovery_key_are_gone_too(): void
    {
        $this->turnItOn($this->owner);
        $first = VaultKey::query()->sole();
        $this->unlockHere($this->owner);
        app(Passphrase::class)->newRecoveryKey($this->owner);
        $this->assertFalse($this->isOnDisk((string) $first->recovery_wrapped_key));
        app(Passphrase::class)->change($this->owner, null, self::PHRASE, 'nine green doors by the sea', 'nine green doors by the sea');
        $this->assertFalse($this->isOnDisk($first->wrapped_key));
    }

    public function test_proof_4_a_database_in_use_is_cleaned_at_the_next_unlock(): void
    {
        $old = VaultKey::query()->sole()->wrapped_key;
        $reader = new PDO('sqlite:'.$this->file);
        $reader->exec('BEGIN');
        $reader->query('select count(*) from vault_keys')->fetchAll();
        DB::statement('PRAGMA busy_timeout = 100');

        $this->turnItOn($this->owner);
        $this->assertSame(OldWraps::LEFT, app(Passphrase::class)->status()->oldWraps);

        $reader->exec('COMMIT');
        $reader = null;
        $this->unlockHere($this->owner);
        $this->assertSame(OldWraps::ERASED, app(Passphrase::class)->status()->oldWraps);
        $this->assertFalse($this->isOnDisk($old));
    }

    private function countOfFiles(): int
    {
        return (int) DB::table('stored_files')->count();
    }
}

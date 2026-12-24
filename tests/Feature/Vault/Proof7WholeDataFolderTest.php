<?php

namespace Tests\Feature\Vault;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupOpener;
use Anvil\Platform\Backup\BackupSchedule;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Support\SqliteSafety;
use App\Attachments\AttachmentService;
use App\Models\StoredFile;
use App\Models\User;
use App\Models\VaultKey;
use App\Taxes\DocumentService;
use App\Vault\RecoveryKey;
use App\Vault\Vault;
use App\Vault\VaultCrypto;
use App\Vault\VaultKeys;
use App\Vault\VaultLocked;
use App\Vault\VaultUnlock;
use FilesystemIterator;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;
use ZipArchive;

/**
 * "Done when › The passphrase" of Keep 0.7, with everything where it is on a
 * real install: the database a SQLite file in the data folder, app.key and
 * backup.key beside it, and a backup the scheduled command made while every
 * session was locked. Tax documents and an attachment. Someone given all of it,
 * the backup opened with backup.key too, opens none; the passphrase, and
 * separately the recovery key, opens every one to its original SHA-256.
 *
 * Proof3BackupAndRestoreTest says the same on every engine, with less of the
 * folder, and restores.
 */
class Proof7WholeDataFolderTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use UsesThePassphrase;

    private ?string $file = null;

    private User $owner;

    private RecoveryKey $recovery;

    /** @var array<int, string> stored file => its original SHA-256 */
    private array $originals = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('About a data folder with the database in it, which is SQLite. Proof 3 runs on every engine.');
        }

        $this->travelTo('2026-12-23 10:00:00');
        $this->file = $this->dataDirectory().DIRECTORY_SEPARATOR.'keep.sqlite';
        touch($this->file);
        config(['anvil.sqlite.wal' => true]);
        config(['database.connections.sqlite' => SqliteSafety::settings(['database' => $this->file, 'url' => null, 'journal_mode' => null] + (array) config('database.connections.sqlite'))]);
        DB::purge('sqlite');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        file_put_contents($this->dataDirectory().'/app.key', (string) config('app.key'));
        $this->assertTrue(BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath()));
        $this->owner = HouseholdRoles::make()['dana'];
    }

    protected function tearDown(): void
    {
        // On Windows an open database file can't be removed.
        if ($this->file !== null) {
            DB::purge('sqlite');
        }

        parent::tearDown();
    }

    private function addADocument(string $title): void
    {
        $bytes = $this->receiptPdf('SYNTHETIC TEST DOCUMENT '.$title);
        $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => $title, 'kind' => 'other', 'from' => null, 'received_on' => null, 'note' => null], 'd.pdf', $bytes);
        $this->originals[$document->stored_file_id] = hash('sha256', $bytes);
    }

    private function addAnAttachment(): void
    {
        $bytes = $this->receiptPdf('SYNTHETIC TEST DOCUMENT receipt');
        $attachment = app(AttachmentService::class)->add($this->typed($this->account(), '2026-12-01', '-10.00', 'Hardware store'), 'r.pdf', $bytes);
        $this->originals[$attachment->stored_file_id] = hash('sha256', $bytes);
    }

    public function test_done_when_the_whole_folder_and_its_backup_open_nothing_and_each_key_opens_everything(): void
    {
        $this->addADocument('Synthetic wage statement');
        $this->addAnAttachment();
        $row = VaultKey::query()->sole();
        $oldWrap = (string) $row->wrapped_key;
        $vaultKey = (string) app(VaultKeys::class)->open($row);
        $this->assertNotNull(VaultCrypto::openVaultKey($oldWrap, app(VaultKeys::class)->installKey()), 'app.key opens it before');

        $this->recovery = $this->turnItOn($this->owner);
        $this->lockEveryone();
        $this->addADocument('Synthetic letter, added while locked');
        $this->assertCount(3, $this->originals);

        // The backup, by the very command the schedule has.
        $commands = array_map(static fn ($event): string => (string) $event->command, $this->theSchedule()->events());
        $this->assertNotSame([], preg_grep('/anvil:backup["\']? --scheduled$/', $commands), implode("\n", $commands));
        $this->assertSame(0, Artisan::call('anvil:backup', ['--scheduled' => true]), Artisan::output());
        $backups = glob($this->dataDirectory().'/backups/*.anvilbak') ?: [];
        $this->assertCount(1, $backups);

        // Every byte there is to be had: each file of the folder, and each file in the backup.
        $folder = [...$this->filesOf($this->dataDirectory()), ...$this->inTheBackup($backups[0])];
        $names = implode("\n", array_keys($folder));
        foreach (['keep.sqlite', 'app.key', 'backup.key', '.anvilbak', 'in the backup: '] as $there) {
            $this->assertStringContainsString($there, $names);
        }

        // Neither a document, nor the vault's key, nor any file's key, nor what app.key opened, nor the passphrase or recovery key is in it.
        $public = (string) VaultKey::query()->sole()->public_key;
        $this->assertTrue($this->has($folder, (string) base64_decode($public, true)), 'the search finds what is there');
        $secrets = ['the vault key' => $vaultKey, 'the old wrap' => (string) base64_decode($oldWrap, true), 'the recovery key\'s bytes' => $this->recovery->random(), 'the key made from it' => $this->recovery->key(), 'the passphrase' => self::PHRASE, 'the recovery key' => $this->recovery->text(), 'a document' => 'SYNTHETIC TEST DOCUMENT'];
        foreach (StoredFile::query()->get() as $stored) {
            $key = $stored->sealed_while_locked === null
                ? VaultCrypto::openFileKey((string) $stored->wrapped_file_key, $vaultKey, (string) $stored->encrypted_sha256, (string) $stored->plain_sha256)
                : VaultCrypto::openFileKeySealedTo((string) $stored->wrapped_file_key, $vaultKey, (string) $stored->encrypted_sha256, (string) $stored->plain_sha256);
            $secrets['the key of file '.$stored->id] = (string) $key;
            $this->assertSame(32, strlen((string) $key));
        }
        foreach ($secrets as $what => $secret) {
            $this->assertFalse($this->has($folder, $secret), "{$what} is in the folder or its backup");
        }

        // Every value in it that could be a key, as it is and as Keep makes a key of app.key, tried on both wraps and on every file's own key.
        $tried = $this->keysToTry($folder);
        $this->assertGreaterThan(5, count($tried));
        $sealed = VaultKey::query()->sole();
        foreach ($tried as $key) {
            foreach ([(string) $sealed->wrapped_key, (string) $sealed->recovery_wrapped_key] as $wrap) {
                $this->assertNull(VaultCrypto::openVaultKey($wrap, $key));
                $this->assertNull(VaultCrypto::openVaultKeyByPassphrase($wrap, $key));
                $this->assertNull(VaultCrypto::openVaultKeyByRecovery($wrap, $key));
            }
            foreach (StoredFile::query()->get() as $stored) {
                $this->assertNull(VaultCrypto::openFileKey((string) $stored->wrapped_file_key, $key, (string) $stored->encrypted_sha256, (string) $stored->plain_sha256));
                $this->assertNull(VaultCrypto::openFileKeySealedTo((string) $stored->wrapped_file_key, $key, (string) $stored->encrypted_sha256, (string) $stored->plain_sha256));
            }
        }

        // Keep itself, given that folder, opens none; with either key, every one.
        $this->assertNoneOpens();
        $this->assertSame(1, $this->unlockHere($this->owner), 'the one added while locked is settled');
        $this->assertSame(0, StoredFile::query()->whereNotNull('sealed_while_locked')->count());
        $this->assertEveryOneOpens();
        $this->lockEveryone();
        $this->assertNoneOpens();
        app(VaultUnlock::class)->unlockWithRecoveryKey($this->aRequest(), $this->owner, $this->recovery->text());
        $this->assertEveryOneOpens();
    }

    /** Without a passphrase the same folder opens everything: the proof above proves something. */
    public function test_without_a_passphrase_the_folder_opens_them(): void
    {
        $this->addADocument('Synthetic wage statement');
        $row = VaultKey::query()->sole();
        $opened = array_filter(array_map(static fn (string $key): ?string => VaultCrypto::openVaultKey((string) $row->wrapped_key, $key), $this->keysToTry($this->filesOf($this->dataDirectory()))));

        $this->assertCount(1, $opened);
    }

    private function theSchedule(): Schedule
    {
        $schedule = new Schedule;
        BackupSchedule::register($schedule);

        return $schedule;
    }

    /** @return array<string, string> name => bytes */
    private function filesOf(string $folder): array
    {
        clearstatcache();
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            // The index of the write-ahead log holds page numbers only, and Windows keeps it locked.
            if (! str_ends_with($file->getFilename(), '-shm')) {
                $bytes = file_get_contents($file->getPathname());
                $this->assertIsString($bytes, $file->getFilename());
                $files[$file->getFilename()] = $bytes;
            }
        }

        return $files;
    }

    /** @return array<string, string> what backup.key opens of a backup, file by file */
    private function inTheBackup(string $path): array
    {
        $opener = new BackupOpener;
        $block = $opener->inspect($path);
        $archive = $this->dataDirectory().'-opened.zip';
        $files = [];

        try {
            $opener->decryptTo($block, $opener->unlock($block, app(KeySource::class)->resolve()), $archive);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive));
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $files['in the backup: '.$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
            }
            $zip->close();
        } finally {
            @unlink($archive);
        }

        $this->assertStringContainsString('vault_keys', implode("\n", array_keys($files)).implode('', $files));

        return $files;
    }

    /** @param  array<string, string>  $folder */
    private function has(array $folder, string $secret): bool
    {
        foreach ($folder as $bytes) {
            foreach (array_unique([$secret, base64_encode($secret), str_replace('/', '\/', base64_encode($secret)), sodium_bin2base64($secret, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), bin2hex($secret)]) as $form) {
                if (str_contains($bytes, $form)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every 32 bytes written as base64 or hexadecimal anywhere in it, and each made into the key Keep makes of app.key.
     *
     * @param  array<string, string>  $folder
     * @return list<string>
     */
    private function keysToTry(array $folder): array
    {
        $keys = [];
        foreach ($folder as $bytes) {
            preg_match_all('~(?<![A-Za-z0-9+/])[A-Za-z0-9+/]{43}=|(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])~', str_replace('\/', '/', $bytes), $found);
            foreach ($found[0] as $text) {
                $keys[] = strlen($text) === 64 ? (string) hex2bin($text) : (string) base64_decode($text, true);
            }
        }
        foreach ($keys as $key) {
            $keys[] = VaultCrypto::installKey('base64:'.base64_encode($key));
        }

        return array_values(array_unique($keys));
    }

    private function assertNoneOpens(): void
    {
        foreach (StoredFile::query()->get() as $stored) {
            try {
                app(Vault::class)->bytes($stored);
                $this->fail('A file opened without the passphrase.');
            } catch (VaultLocked) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function assertEveryOneOpens(): void
    {
        $opened = [];
        foreach (StoredFile::query()->orderBy('id')->get() as $stored) {
            $opened[$stored->id] = hash('sha256', app(Vault::class)->bytes($stored));
        }

        ksort($this->originals);
        $this->assertSame($this->originals, $opened);
    }
}

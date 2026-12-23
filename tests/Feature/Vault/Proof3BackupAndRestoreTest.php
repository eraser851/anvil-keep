<?php

namespace Tests\Feature\Vault;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\User;
use App\Models\VaultKey;
use App\Support\KeepException;
use App\Taxes\DocumentService;
use App\Vault\OlderBackups;
use App\Vault\RecoveryKey;
use App\Vault\Vault;
use App\Vault\VaultCrypto;
use App\Vault\VaultKeys;
use App\Vault\VaultLocked;
use App\Vault\VaultUnlock;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * KEEP_0.7_PLAN.md section E, proof 3, on whichever engine the suite runs: a
 * backup made with the passphrase on, while everything is locked, carries no
 * vault key, and restored into a new, empty install every document opens with
 * the old passphrase and, separately, with the recovery key. And the "Done
 * when" line about someone who has the whole data folder.
 */
class Proof3BackupAndRestoreTest extends TestCase
{
    use MakesReceipts;
    use RunsOnEngines;
    use UsesThePassphrase;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    /** @var array<int, string> document id => plain bytes */
    private array $plain = [];

    private RecoveryKey $recovery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->users = HouseholdRoles::make();
        $this->document('Synthetic wage statement');
        $this->document('Synthetic receipt');
        $this->assertTrue(BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath()));
    }

    private function document(string $title): void
    {
        $bytes = $this->receiptPdf('SYNTHETIC TEST DOCUMENT '.$title);
        $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => $title, 'kind' => 'other', 'from' => null, 'received_on' => null, 'note' => null], 'd.pdf', $bytes);
        $this->plain[$document->id] = $bytes;
    }

    /** On, with one more document added while locked, and everyone's session locked. */
    private function withThePassphraseOn(): void
    {
        $this->recovery = $this->turnItOn($this->users['dana']);
        $this->lockEveryone();
        $this->document('Synthetic letter, added while locked');
        $this->travel(1)->minutes();
    }

    /** @return string the path of the newest backup */
    private function backUp(): string
    {
        $this->assertSame(0, Artisan::call('anvil:backup', [], $output = new BufferedOutput), $output->fetch());
        $all = glob($this->dataDirectory().'/backups/*.anvilbak') ?: [];
        sort($all);

        return (string) end($all);
    }

    private function restoreIntoANewEmptyInstall(string $backup): void
    {
        $kept = $this->dataDirectory().'-kept';
        mkdir($kept, 0700);
        copy($backup, $kept.'/b.anvilbak');
        copy(app(KeySource::class)->defaultKeyFilePath(), $kept.'/b.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            array_map('unlink', glob($kept.'/*') ?: []);
            rmdir($kept);
        });

        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        foreach (Vault::store()->hashes() as $hash) {
            Vault::store()->delete($hash);
        }
        @unlink(app(InstallState::class)->path());
        @unlink(app(SettingsStore::class)->path());
        @unlink(app(KeySource::class)->defaultKeyFilePath());
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->lockEveryone();
        $this->assertSame([0, []], [TaxDocument::query()->count(), Vault::store()->hashes()]);

        $this->assertSame(0, Artisan::call('anvil:backup:restore', ['file' => $kept.'/b.anvilbak', '--key-file' => $kept.'/b.key'], $output = new BufferedOutput), $output->fetch());
        $this->lockEveryone();
    }

    private function assertNoneOpens(): void
    {
        foreach (TaxDocument::query()->with('storedFile')->get() as $document) {
            try {
                app(Vault::class)->bytes($document->storedFile);
                $this->fail('A document opened without the passphrase.');
            } catch (VaultLocked) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function assertEveryOneOpens(): void
    {
        $this->assertCount(3, $this->plain);
        $this->assertSame(3, TaxDocument::query()->count());

        foreach (TaxDocument::query()->with('storedFile')->get() as $document) {
            $this->assertSame(hash('sha256', $this->plain[$document->id]), hash('sha256', app(Vault::class)->bytes($document->storedFile)));
        }
    }

    public function test_proof_3_a_backup_made_while_locked_carries_no_vault_key_and_restores_to_open_with_the_passphrase(): void
    {
        $this->withThePassphraseOn();
        $backup = $this->backUp();
        $this->assertSame([], app(BackupService::class)->verify($backup, app(KeySource::class)->resolve())->secrets);
        $row = VaultKey::query()->sole()->getAttributes();

        $this->restoreIntoANewEmptyInstall($backup);
        $this->assertSame($row, VaultKey::query()->sole()->getAttributes(), 'the wraps came as they were');
        $this->assertSame(0, HistoryEntry::query()->where('action', Action::VAULT_RESTORED_WITHOUT_KEY)->count());
        $this->assertNoneOpens();
        $this->assertSame(1, $this->unlockHere($this->users['dana']));
        $this->assertEveryOneOpens();
    }

    public function test_proof_3_the_same_restore_opens_with_the_recovery_key_alone(): void
    {
        $this->withThePassphraseOn();
        $this->restoreIntoANewEmptyInstall($this->backUp());
        $this->assertNoneOpens();
        app(VaultUnlock::class)->unlockWithRecoveryKey($this->aRequest(), $this->users['dana'], $this->recovery->text());
        $this->assertEveryOneOpens();
    }

    public function test_proof_3_a_backup_made_from_an_unlocked_session_carries_no_vault_key_either(): void
    {
        $this->withThePassphraseOn();
        $this->unlockHere($this->users['dana']);
        $this->assertSame([], app(BackupService::class)->verify($this->backUp(), app(KeySource::class)->resolve())->secrets);
    }

    public function test_done_when_the_whole_data_folder_without_the_passphrase_opens_nothing(): void
    {
        $this->withThePassphraseOn();
        $this->backUp();

        // What is there to try with: app.key, backup.key, and every value of the database and of the backup's rows.
        $appKey = (string) base64_decode(substr((string) config('app.key'), 7), true);
        $backupKey = trim((string) file_get_contents(app(KeySource::class)->defaultKeyFilePath()));
        $row = VaultKey::query()->sole();
        $candidates = [$appKey, app(VaultKeys::class)->installKey(), hash('sha256', $backupKey, true), sodium_crypto_generichash($backupKey, '', 32), sodium_crypto_generichash('anvil-keep/recovery-key/v1', $appKey, 32), (string) base64_decode((string) $row->public_key, true)];
        foreach ($candidates as $key) {
            foreach ([(string) $row->wrapped_key, (string) $row->recovery_wrapped_key] as $wrap) {
                $this->assertNull(VaultCrypto::openVaultKey($wrap, $key));
                $this->assertNull(VaultCrypto::openVaultKeyByPassphrase($wrap, $key));
                $this->assertNull(VaultCrypto::openVaultKeyByRecovery($wrap, $key));
            }
        }
        $this->assertNoneOpens();

        // No plain byte of a document is in the folder. (That the old wrap is gone from the database file: proof 4.)
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dataDirectory(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertFalse(str_contains((string) @file_get_contents($file->getPathname()), 'SYNTHETIC TEST DOCUMENT'), $file->getFilename());
        }

        $this->unlockHere($this->users['dana']);
        $this->assertEveryOneOpens();
        $this->lockEveryone();
        $this->assertNoneOpens();
        app(VaultUnlock::class)->unlockWithRecoveryKey($this->aRequest(), $this->users['dana'], $this->recovery->text());
        $this->assertEveryOneOpens();
    }

    public function test_the_backups_from_before_are_removed_only_when_asked_and_only_after_a_good_one_since(): void
    {
        $older = app(OlderBackups::class);
        $first = $this->backUp();
        $this->assertSame(['vault_key'], app(BackupService::class)->verify($first, app(KeySource::class)->resolve())->secrets);
        $this->assertSame([], $older->list(), 'none while the passphrase is off');

        $this->travel(1)->minutes();
        $this->withThePassphraseOn();
        $this->assertSame([basename($first)], array_map(static fn ($f): string => $f->name, $older->list()));
        $refused = function () use ($older): void {
            try {
                $older->remove($this->users['dana']);
                $this->fail('They were removed.');
            } catch (KeepException $e) {
                $this->assertStringContainsString('the older ones were kept', $e->getMessage());
            }
        };
        $refused();
        $this->assertFileExists($first);

        // The next day, as the platform keeps one of each day. One made since, but damaged: it proves nothing.
        $this->travel(1)->days();
        $second = $this->backUp();
        $good = (string) file_get_contents($second);
        file_put_contents($second, substr($good, 0, -40));
        $refused();
        $this->assertFileExists($first);

        file_put_contents($second, $good);
        $this->assertSame(basename($second), $older->checkedSince()?->name);
        $this->assertSame(['removed' => [basename($first)], 'failed' => []], $older->remove($this->users['dana']));
        $this->assertFileDoesNotExist($first);
        $this->assertFileExists($second);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VAULT_OLD_BACKUPS_REMOVED)->count());
        $this->assertSame(3, StoredFile::query()->count());
    }
}

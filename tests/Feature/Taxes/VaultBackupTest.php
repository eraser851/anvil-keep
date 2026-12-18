<?php

namespace Tests\Feature\Taxes;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Install\SetupDatabase;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use Anvil\Platform\Transfer\Exporter;
use App\Attachments\AttachmentService;
use App\History\Action;
use App\Models\Attachment;
use App\Models\HistoryEntry;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\VaultKey;
use App\Taxes\DocumentService;
use App\Vault\Vault;
use App\Vault\VaultException;
use App\Vault\VaultKeyKeeper;
use App\Vault\VaultKeys;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FakeSetupDatabase;
use Tests\Support\MakesReceipts;
use Tests\TestCase;
use ZipArchive;

/**
 * Keep 0.6, the vault in backups, exports and restores (KEEP_0.6_PLAN.md
 * section B as corrected December 16, Z9; "Done when"): a backup carries the
 * vault key inside its own encryption, so a backup restored into a new,
 * empty install with another application key opens every document, from the
 * command and from the setup pages; a backup without the key restores
 * safely and says what happened; an export holds the documents only as they
 * are stored, encrypted, and never their key. Attachments still in the clear
 * when a backup was made (an upgrade not finished) come back in the clear and
 * are encrypted by the next upgrade run; one damaged document stops a backup
 * until it is removed or its file is added again.
 */
class VaultBackupTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use RunsOnEngines;

    /** @var array<int, string> document id => plain bytes */
    private array $plain = [];

    private function addDocuments(): void
    {
        foreach (['Synthetic wage statement', 'Synthetic receipt', 'Synthetic letter'] as $i => $title) {
            $bytes = $this->receiptPdf('SYNTHETIC TEST DOCUMENT '.$i.' '.$title);
            $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => $title, 'kind' => 'other', 'from' => null, 'received_on' => '2027-01-1'.$i, 'note' => null], 'd'.$i.'.pdf', $bytes);
            $this->plain[$document->id] = $bytes;
        }
    }

    /** @return array{0: string, 1: string} the backup file and its key file, kept outside the data folder */
    private function backUp(): array
    {
        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backups = glob(dirname($keyPath).DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'*.anvilbak') ?: [];
        $this->assertCount(1, $backups);

        $kept = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keep-vault-backup-'.bin2hex(random_bytes(6));
        mkdir($kept, 0700, true);
        copy($backups[0], $kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
        copy($keyPath, $kept.DIRECTORY_SEPARATOR.'backup.key');
        $this->beforeApplicationDestroyed(static function () use ($kept): void {
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.anvilbak');
            @unlink($kept.DIRECTORY_SEPARATOR.'backup.key');
            @rmdir($kept);
        });

        return [$kept.DIRECTORY_SEPARATOR.'backup.anvilbak', $kept.DIRECTORY_SEPARATOR.'backup.key'];
    }

    /** A new computer: an empty database of this version, an empty data folder, and an application key of its own. */
    private function aNewEmptyInstall(): void
    {
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true], $output), $output->fetch());
        foreach (Vault::store()->hashes() as $hash) {
            Vault::store()->delete($hash);
        }
        @unlink(app(InstallState::class)->path());
        @unlink(app(SettingsStore::class)->path());
        @unlink(app(KeySource::class)->defaultKeyFilePath());
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        app(VaultKeys::class)->forget();
        $this->assertSame([], Vault::store()->hashes());
        $this->assertSame(0, TaxDocument::query()->count());
    }

    private function assertEveryDocumentOpens(): void
    {
        $this->assertCount(count($this->plain), TaxDocument::query()->get());

        foreach (TaxDocument::query()->with('storedFile')->get() as $document) {
            $bytes = app(Vault::class)->bytes($document->storedFile);
            $this->assertSame($this->plain[$document->id], $bytes, "{$document->title} opens to what was added");
            $this->assertSame(hash('sha256', $this->plain[$document->id]), $document->storedFile->plain_sha256);
            $response = $this->get(route('taxes.documents.open', $document))->assertOk();
            $this->assertSame($this->plain[$document->id], $response->streamedContent());
        }
    }

    public function test_a_backup_carries_the_vault_key_inside_its_own_encryption(): void
    {
        $this->addDocuments();
        [$backup, $key] = $this->backUp();

        $verified = app(BackupService::class)->verify($backup, app(KeySource::class)->resolve());
        $this->assertSame(['vault_key'], $verified->secrets);
        $this->assertSame(['attachments' => 0, 'vault' => 3], $verified->storedFiles);

        // Nothing of the plain files or the key is readable in the file itself.
        $bytes = (string) file_get_contents($backup);
        foreach ($this->plain as $plain) {
            $this->assertStringNotContainsString(substr($plain, 0, 64), $bytes);
        }
        $this->assertStringNotContainsString('%PDF', $bytes);
    }

    public function test_attachments_still_in_the_clear_in_a_backup_are_encrypted_by_the_next_upgrade_run_after_a_restore(): void
    {
        // A backup made before the upgrade had encrypted every attachment: two still in the clear, as 0.4 kept them.
        $t = $this->typed($this->account('Everyday Checking'), '2026-10-01', '-10.00', 'Hardware store');
        $plain = [];
        foreach (['a.pdf' => $this->receiptPdf('SYNTHETIC one'), 'b.pdf' => $this->receiptPdf('SYNTHETIC two')] as $name => $bytes) {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $hash = AttachmentService::store()->putStream($stream);
            fclose($stream);
            $plain[$hash] = $bytes;
            DB::table('attachments')->insert(['transaction_id' => $t->id, 'original_name' => $name, 'media_type' => 'application/pdf', 'size_bytes' => strlen($bytes), 'sha256' => $hash, 'stored_file_id' => null, 'added_by' => null, 'created_at' => '2026-10-24 09:00:00', 'updated_at' => '2026-10-24 09:00:00']);
        }
        [$backup, $key] = $this->backUp();
        $this->assertSame(['attachments' => 2, 'vault' => 0], app(BackupService::class)->verify($backup, app(KeySource::class)->resolve())->storedFiles);

        // The new computer's data folder has none of them.
        foreach (AttachmentService::store()->hashes() as $hash) {
            AttachmentService::store()->delete($hash);
        }
        $this->aNewEmptyInstall();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);
        $this->assertCount(2, AttachmentService::store()->hashes(), 'restored as they were kept, in the clear');

        [$exit, $output] = $this->runCommand('keep:vault:upgrade');
        $this->assertSame(0, $exit, $output);
        $this->assertSame([], AttachmentService::store()->hashes(), 'none left in the clear');
        $this->assertSame(0, Attachment::query()->whereNull('stored_file_id')->count());
        foreach (Attachment::query()->get() as $attachment) {
            $this->assertSame($plain[$attachment->sha256], app(Vault::class)->bytes(StoredFile::query()->findOrFail($attachment->stored_file_id)));
        }
    }

    public function test_a_damaged_document_stops_a_backup_until_it_is_removed_or_its_file_is_added_again(): void
    {
        $this->addDocuments();
        $keyPath = app(KeySource::class)->defaultKeyFilePath();
        $this->assertTrue(BackupKeyFile::create($keyPath));
        [$first, $second] = TaxDocument::query()->with('storedFile')->orderBy('id')->take(2)->get()->all();

        $damage = static function (TaxDocument $document): void {
            $path = Vault::store()->path($document->storedFile->encrypted_sha256);
            $bytes = (string) file_get_contents($path);
            $bytes[40] = chr(ord($bytes[40]) ^ 1);
            file_put_contents($path, $bytes);
        };

        // Damaged: the backup is refused, naming the store and the file's checksum; the document's page says it can't be opened.
        $damage($first);
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('no longer matches its checksum', $output);
        $this->assertStringContainsString($first->storedFile->encrypted_sha256, $output);
        $this->get(route('taxes.documents.show', $first))->assertOk()->assertSeeText("This document can't be opened.");

        // The same file added again on its page: the damaged copy is replaced, and the backup is made.
        $this->post(route('taxes.documents.file', $first), ['file' => UploadedFile::fake()->createWithContent('again.pdf', $this->plain[$first->id])])->assertRedirect();
        $this->assertTrue(app(Vault::class)->opens($first->refresh()->storedFile));
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);

        // Another damaged, then removed for good: the backup is made again.
        $damage($second);
        [$exit] = $this->runCommand('anvil:backup');
        $this->assertNotSame(0, $exit);
        $this->delete(route('taxes.documents.destroy', $second))->assertRedirect();
        [$exit, $output] = $this->runCommand('anvil:backup');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_backup_made_before_the_vault_has_a_key_carries_no_secret_as_before(): void
    {
        $this->assertSame(0, VaultKey::query()->count());
        [$backup] = $this->backUp();

        // No secret, so the archive inside is written as before 0.6 (the shared platform writes format 3 only with one).
        $verified = app(BackupService::class)->verify($backup, app(KeySource::class)->resolve());
        $this->assertSame([], $verified->secrets);
        $this->assertSame(0, VaultKey::query()->count(), 'making a backup makes no key');
    }

    public function test_a_backup_restored_into_a_new_empty_install_with_another_key_opens_every_document(): void
    {
        $this->addDocuments();
        $before = VaultKey::query()->sole()->wrapped_key;
        [$backup, $key] = $this->backUp();
        $this->aNewEmptyInstall();

        [$exit, $output] = $this->runCommand('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);

        $row = VaultKey::query()->sole();
        $this->assertNotSame($before, $row->wrapped_key, 'sealed again under this install\'s key');
        $this->assertNotNull($row->rewrapped_at);
        $this->assertFalse(app(VaultKeys::class)->anyLocked());
        $this->assertEveryDocumentOpens();
        $this->assertSame(0, HistoryEntry::query()->where('action', Action::VAULT_RESTORED_WITHOUT_KEY)->count());
    }

    public function test_a_backup_restored_from_the_setup_pages_of_a_new_install_opens_every_document(): void
    {
        $this->addDocuments();
        [$backup, $key] = $this->backUp();
        $this->aNewEmptyInstall();
        Auth::logout();

        // The setup pages, as on a new computer: the code, the database, then "Restore a backup".
        config(['anvil.database_from_environment' => false]);
        $this->app->instance(SetupDatabase::class, new FakeSetupDatabase);
        $this->post(route('install.unlock'), ['code' => app(SetupCode::class)->current()])->assertRedirect(route('install.database'));
        $this->post(route('install.database.store'), ['driver' => 'sqlite', 'file' => 'keep.sqlite'])->assertRedirect(route('install.owner'));
        $this->from(route('install.restore'))->post(route('install.restore.store'), [
            'backup' => UploadedFile::fake()->createWithContent('backup.anvilbak', (string) file_get_contents($backup)),
            'key_file' => UploadedFile::fake()->createWithContent('backup.key', (string) file_get_contents($key)),
        ])->assertRedirect(route('login'));

        $this->assertTrue(app(InstallState::class)->isInstalled());
        app(VaultKeys::class)->forget();
        $this->actingAs($this->signedInUser());
        $this->assertNotNull(VaultKey::query()->sole()->rewrapped_at);
        $this->assertEveryDocumentOpens();
    }

    public function test_a_backup_without_the_vault_key_restores_safely_and_says_what_happened(): void
    {
        $this->addDocuments();

        // A backup made by a build that carried no vault key: no keeper while it is made.
        config(['anvil.backup_secrets' => []]);
        [$backup, $key] = $this->backUp();
        $this->assertSame([], app(BackupService::class)->verify($backup, app(KeySource::class)->resolve())->secrets);
        config(['anvil.backup_secrets' => ['vault_key' => VaultKeyKeeper::class]]);

        $this->aNewEmptyInstall();
        [$exit, $output] = $this->runCommand('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);

        // Every row and file is back; no document opens, and nothing decrypted is sent.
        $this->assertCount(3, TaxDocument::query()->get());
        $this->assertCount(3, Vault::store()->hashes());
        $this->assertTrue(app(VaultKeys::class)->anyLocked());
        $entry = HistoryEntry::query()->where('action', Action::VAULT_RESTORED_WITHOUT_KEY)->sole();
        $this->assertSame(['files' => 3, 'keys' => 1], $entry->new_values);

        $document = TaxDocument::query()->orderBy('id')->firstOrFail();
        $this->get(route('taxes.documents.open', $document))->assertRedirect(route('taxes.documents.show', $document));
        $this->get(route('taxes.documents.show', $document))->assertOk()->assertSeeText(VaultException::CANT_OPEN, false);
        $this->get(route('taxes.documents', ['year' => 2026]))->assertOk()
            ->assertSeeText('Some documents can\'t be opened with this install\'s key.', false)
            ->assertSeeText('They came with a backup or export that didn\'t carry the key that opens them', false);

        // A new document is stored under a new key, and opens.
        $new = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'New', 'kind' => 'other', 'from' => null, 'received_on' => null, 'note' => null], 'n.pdf', $this->receiptPdf('new'));
        $this->assertTrue(app(Vault::class)->opens($new->storedFile));
        $this->assertSame(2, VaultKey::query()->count());
    }

    public function test_a_backup_whose_vault_key_does_not_match_its_files_is_refused_and_nothing_is_restored(): void
    {
        $this->addDocuments();
        // The key row changed under the files (as a damaged or mixed-up backup would carry it).
        $files = StoredFile::query()->orderBy('id')->get();
        DB::table('stored_files')->where('id', $files[0]->id)->update(['wrapped_file_key' => $files[1]->wrapped_file_key]);
        [$backup, $key] = $this->backUp();
        $this->aNewEmptyInstall();

        [$exit, $output] = $this->runCommand('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('The vault key in this backup does not open the documents stored with it', $output);
        $this->assertSame(0, TaxDocument::query()->count());
    }

    public function test_an_export_holds_the_documents_only_as_stored_never_decrypted_and_never_their_key(): void
    {
        $this->addDocuments();
        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.'exports';
        @mkdir($folder, 0700, true);
        $path = app(Exporter::class)->export($folder.DIRECTORY_SEPARATOR.'export.zip')->path;

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $names[] = $name;
            $bytes = (string) $zip->getFromIndex($i);
            $this->assertStringNotContainsString('%PDF', $bytes, "{$name} holds no PDF");
            $this->assertStringNotContainsString('SYNTHETIC TEST DOCUMENT', $bytes, "{$name} holds no document's text");
        }
        $zip->close();

        $this->assertNotContains('data/secrets.json', $names);
        $vault = array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'files/vault/')));
        $this->assertCount(3, $vault);
        foreach (StoredFile::query()->pluck('encrypted_sha256') as $hash) {
            $this->assertContains('files/vault/'.$hash, $vault);
        }
    }

    public function test_a_year_s_documents_download_decrypted_only_from_the_documents_page(): void
    {
        $this->addDocuments();
        $response = $this->get(route('taxes.documents.download', ['year' => 2026]))->assertOk();
        $response->assertHeader('Content-Type', 'application/zip');
        $file = tempnam(sys_get_temp_dir(), 'keep-docs-');
        file_put_contents($file, $response->streamedContent());
        $this->beforeApplicationDestroyed(static fn () => @unlink($file));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file, ZipArchive::CHECKCONS));
        $this->assertSame(3, $zip->numFiles);
        $i = 0;
        foreach (TaxDocument::query()->orderBy('id')->get() as $document) {
            $i++;
            $name = (string) $zip->getNameIndex($i - 1);
            $this->assertStringStartsWith('documents/DOC-'.$i.'-', $name);
            $this->assertSame($this->plain[$document->id], $zip->getFromIndex($i - 1));
        }
        $zip->close();
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::TAX_DOCUMENTS_DOWNLOADED)->count());

        // One that can't be opened: nothing is downloaded, and the page says which.
        $first = TaxDocument::query()->orderBy('id')->firstOrFail();
        file_put_contents(Vault::store()->path($first->storedFile->encrypted_sha256), 'damaged');
        $this->get(route('taxes.documents.download', ['year' => 2026]))->assertRedirect(route('taxes.documents', ['year' => 2026]))
            ->assertSessionHasErrors(['form']);
    }

    /** @return array{0: int, 1: string} */
    private function runCommand(string $command, array $parameters = []): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call($command, $parameters, $output);

        return [$exit, $output->fetch()];
    }
}

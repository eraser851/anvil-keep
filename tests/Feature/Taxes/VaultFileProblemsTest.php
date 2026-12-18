<?php

namespace Tests\Feature\Taxes;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\KeySource;
use App\Attachments\AttachmentService;
use App\History\Action;
use App\Models\Attachment;
use App\Models\HistoryEntry;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\User;
use App\Taxes\DocumentService;
use App\Vault\FileProblems;
use App\Vault\Vault;
use App\Vault\VaultException;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.6, the damaged-document mark: a document or an attachment whose
 * stored file is missing, no longer matches its name, or doesn't open with
 * this install's key is marked on Taxes › Documents and listed at its top
 * with a link; a missing or resized file is found on every view (a stat), a
 * byte changed in place by "Check the files" (recorded in the history); and
 * Settings › Backups and Export name what a damaged file belongs to.
 */
class VaultFileProblemsTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private function document(string $title, int $year = 2026): TaxDocument
    {
        return app(DocumentService::class)->add(['tax_year' => $year, 'title' => $title, 'kind' => 'receipt', 'from' => null, 'received_on' => '2026-12-01', 'note' => null], 'd.pdf', $this->receiptPdf('SYNTHETIC TEST DOCUMENT '.$title))->load('storedFile');
    }

    /** Settings › Backups and Export are for the owner, the first account. */
    private function signInAsTheOwner(): void
    {
        $this->actingAs(User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => 'a long synthetic password']));
    }

    private function flipAByte(StoredFile $file): void
    {
        $path = Vault::store()->path($file->encrypted_sha256);
        $bytes = (string) file_get_contents($path);
        $bytes[40] = chr(ord($bytes[40]) ^ 1);
        file_put_contents($path, $bytes);
    }

    public function test_a_missing_or_cut_file_is_marked_on_every_view_without_a_check(): void
    {
        $fine = $this->document('Fine statement');
        $missing = $this->document('Missing statement');
        $cut = $this->document('Cut statement');
        unlink(Vault::store()->path($missing->storedFile->encrypted_sha256));
        $path = Vault::store()->path($cut->storedFile->encrypted_sha256);
        file_put_contents($path, substr((string) file_get_contents($path), 0, 50));

        $page = $this->get(route('taxes.documents', ['year' => 2026]))->assertOk();
        $page->assertSeeText("2 documents or attachments can't be opened.");
        $page->assertSeeText('Missing statement (2026 document): '.FileProblems::SAYS[FileProblems::MISSING]);
        $page->assertSeeText('Cut statement (2026 document): '.FileProblems::SAYS[FileProblems::DAMAGED]);
        $page->assertSee(route('taxes.documents.show', $missing), false);
        $html = $page->getContent();
        $this->assertSame(2, substr_count($html, 'data-cant-open'), 'each of the two marked in the list, in words');
        $this->assertStringNotContainsString('Fine statement (2026 document)', $html);
        $this->assertSame(0, HistoryEntry::query()->where('action', Action::VAULT_FILES_CHECKED)->count(), 'the quick check records nothing');
        $page->assertSeeText('Not checked yet.');
        unset($fine);
    }

    public function test_a_byte_changed_in_place_is_found_by_check_the_files_and_clears_once_the_file_is_added_again(): void
    {
        $document = $this->document('Synthetic wage statement');
        $plain = app(Vault::class)->bytes($document->storedFile);
        $this->flipAByte($document->storedFile);

        // The size is the same: the quick check can't see it.
        $this->get(route('taxes.documents', ['year' => 2026]))->assertOk()->assertDontSee('data-vault-problems', false);

        $this->post(route('taxes.documents.check'), ['year' => 2026])->assertRedirect(route('taxes.documents', ['year' => 2026]))
            ->assertSessionHas('status', "Checked 1 file in the data folder: 1 document or attachment can't be opened.");
        $entry = HistoryEntry::query()->where('action', Action::VAULT_FILES_CHECKED)->sole();
        $this->assertSame(1, $entry->new_values['checked']);
        $this->assertSame([['store' => 'vault', 'hash' => $document->storedFile->encrypted_sha256, 'stored_file_id' => $document->storedFile->id, 'problem' => FileProblems::DAMAGED]], $entry->new_values['problems']);

        $page = $this->get(route('taxes.documents', ['year' => 2026]))->assertOk();
        $page->assertSeeText("1 document or attachment can't be opened.");
        $page->assertSeeText('Backups and exports stop while a file no longer matches its checksum');
        $page->assertSeeText("Can't be opened");
        $page->assertDontSeeText('Not checked yet.');
        $this->get(route('taxes.documents.show', $document))->assertOk()->assertSee('data-stops-backups', false);

        // Added again: the damaged copy is replaced, and the mark goes without another check.
        $this->post(route('taxes.documents.file', $document), ['file' => UploadedFile::fake()->createWithContent('again.pdf', $plain)])->assertRedirect();
        $this->get(route('taxes.documents', ['year' => 2026]))->assertOk()->assertDontSee('data-vault-problems', false)->assertDontSee('data-cant-open', false);
        $this->get(route('taxes.documents.show', $document->refresh()))->assertOk()->assertDontSee('data-stops-backups', false);
    }

    public function test_a_file_that_matches_its_name_but_does_not_open_is_marked_without_saying_backups_stop(): void
    {
        $one = $this->document('Synthetic letter');
        $two = $this->document('Synthetic receipt');

        // One file's key, wrapped for another file: it matches its name, and can't be opened.
        StoredFile::query()->whereKey($one->storedFile->id)->update(['wrapped_file_key' => $two->storedFile->wrapped_file_key]);
        $this->post(route('taxes.documents.check'), ['year' => 2026])->assertRedirect();

        $page = $this->get(route('taxes.documents', ['year' => 2026]))->assertOk();
        $page->assertSeeText('Synthetic letter (2026 document): '.VaultException::CANT_OPEN);
        $page->assertDontSeeText('Backups and exports stop');
        $this->get(route('taxes.documents.show', $one))->assertOk()->assertSeeText("This document can't be opened.")->assertDontSee('data-stops-backups', false);
    }

    public function test_a_damaged_attachment_is_listed_with_its_transaction_and_named_on_settings_backups(): void
    {
        $this->signInAsTheOwner();
        $this->assertTrue(BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath()));
        $t = $this->typed($this->account('Everyday Checking'), '2026-10-03', '-42.10', 'Hardware store');
        $attachment = app(AttachmentService::class)->add($t, 'receipt.pdf', $this->receiptPdf('SYNTHETIC receipt'));
        $file = StoredFile::query()->findOrFail($attachment->stored_file_id);

        // Nothing wrong: the pages are as the platform made them.
        $this->get(route('backups.show'))->assertOk()->assertDontSee('data-damaged-files', false);

        $this->flipAByte($file);
        $this->post(route('backups.run'))->assertRedirect(route('backups.show'));
        $page = $this->get(route('backups.show'))->assertOk();
        $page->assertSeeText('no longer matches its checksum');
        $page->assertSee('data-damaged-files', false);
        $page->assertSeeText('The damaged file belongs to:');
        $page->assertSeeText('receipt.pdf, attached to Oct 3, 2026, Hardware store, −$42.10');
        $page->assertSee(route('transactions.edit', $t).'#files', false);

        $this->post(route('taxes.documents.check'), ['year' => 2026])->assertRedirect();
        $this->get(route('taxes.documents', ['year' => 2026]))->assertOk()
            ->assertSeeText('receipt.pdf, attached to Oct 3, 2026, Hardware store, −$42.10: '.FileProblems::SAYS[FileProblems::DAMAGED]);

        // Removed: the next backup is made, and nothing is listed.
        app(AttachmentService::class)->remove(Attachment::query()->findOrFail($attachment->id));
        $this->post(route('backups.run'))->assertRedirect(route('backups.show'))->assertSessionHasNoErrors();
        $this->get(route('taxes.documents', ['year' => 2026]))->assertOk()->assertDontSee('data-vault-problems', false);
    }

    public function test_settings_export_names_the_damaged_document_with_a_link(): void
    {
        $this->signInAsTheOwner();
        $document = $this->document('Synthetic brokerage statement', 2025);
        $this->flipAByte($document->storedFile);

        $this->post(route('export.download'))->assertRedirect(route('export.show'));
        $page = $this->get(route('export.show'))->assertOk();
        $page->assertSeeText('Synthetic brokerage statement (2025 document)');
        $page->assertSee(route('taxes.documents.show', $document), false);
    }
}

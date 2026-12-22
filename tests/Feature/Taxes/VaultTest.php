<?php

namespace Tests\Feature\Taxes;

use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\VaultKey;
use App\Taxes\DocumentService;
use App\Vault\Vault;
use App\Vault\VaultCrypto;
use App\Vault\VaultException;
use App\Vault\VaultKeys;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.6, the vault (KEEP_0.6_PLAN.md section B, Z7; "Done when"): the
 * encryption itself, a document's way in and out, and every refusal and
 * failure the mockups draw, on small synthetic files made by the test.
 */
class VaultTest extends TestCase
{
    use MakesReceipts;
    use ParsesHtml;
    use RunsOnEngines;

    private function pdf(string $text = 'Synthetic test document'): string
    {
        return $this->receiptPdf($text);
    }

    /** @param  array<string, mixed>  $values */
    private function document(string $bytes, array $values = []): TaxDocument
    {
        return app(DocumentService::class)->add($values + [
            'tax_year' => 2026,
            'title' => 'Synthetic wage statement',
            'kind' => 'wage_statement',
            'from' => 'An employer',
            'received_on' => '2027-01-16',
            'note' => null,
        ], 'statement.pdf', $bytes);
    }

    /** Two people add the same file at the same moment: the second one's row is refused by the unique key, and the first one's is used. */
    public function test_a_file_stored_by_someone_else_at_the_same_moment_is_used(): void
    {
        $plain = $this->pdf('The same file, twice at once');
        $theirs = null;
        StoredFile::creating(static function () use ($plain, &$theirs): void {
            if ($theirs === null) {
                $theirs = 0;
                $theirs = app(Vault::class)->put($plain)->id;
            }
        });

        $document = $this->document($plain);

        $this->assertSame($theirs, $document->stored_file_id);
        $stored = StoredFile::query()->sole();
        $this->assertSame($plain, app(Vault::class)->bytes($stored));
        $this->assertSame([$stored->encrypted_sha256], Vault::store()->hashes(), 'the second copy is gone again');
    }

    public function test_a_stored_file_holds_none_of_the_plain_bytes_and_opens_to_its_sha256(): void
    {
        $plain = $this->pdf('A line that must never be on disk in the clear');
        $document = $this->document($plain);
        $stored = $document->storedFile;

        $bytes = (string) file_get_contents(Vault::store()->path($stored->encrypted_sha256));
        $this->assertStringNotContainsString('%PDF', $bytes);
        $this->assertStringNotContainsString('must never be on disk', $bytes);
        $this->assertSame($stored->encrypted_sha256, hash('sha256', $bytes), 'named by the SHA-256 of its encrypted bytes');
        $this->assertSame(hash('sha256', $plain), $stored->plain_sha256);
        $this->assertSame(strlen($plain), $stored->plain_bytes);
        $this->assertSame(strlen($bytes), $stored->encrypted_bytes);
        $this->assertSame(strlen($plain) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES, strlen($bytes), 'one chunk, 17 bytes more');
        $this->assertSame($plain, app(Vault::class)->bytes($stored));

        // Nothing in the data folder's scratch space is left behind, and nothing there was ever plain.
        $this->assertSame([], glob($this->dataDirectory().'/tmp/.anvil-vault-*') ?: []);

        // The key rows hold only sealed keys.
        $key = VaultKey::query()->sole();
        $this->assertSame(VaultCrypto::WRAPPING, $key->wrapping);
        $this->assertNotSame(32, strlen((string) base64_decode($key->wrapped_key, true)));
        $this->assertSame(24 + 32 + 16, strlen((string) base64_decode($key->wrapped_key, true)));
    }

    public function test_a_file_of_several_chunks_is_streamed_and_checked(): void
    {
        $plain = random_bytes(VaultCrypto::CHUNK * 3 + 123);
        $stored = app(Vault::class)->put($plain);

        $this->assertSame(strlen($plain) + 4 * SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES, $stored->encrypted_bytes, 'four chunks');
        $pieces = [];
        app(Vault::class)->open($stored, function (string $chunk) use (&$pieces): void {
            $pieces[] = strlen($chunk);
        });
        $this->assertSame([VaultCrypto::CHUNK, VaultCrypto::CHUNK, VaultCrypto::CHUNK, 123], $pieces);

        // A plain file of exactly whole chunks still ends with its last chunk marked final.
        $whole = app(Vault::class)->put(random_bytes(VaultCrypto::CHUNK * 2));
        $this->assertTrue(app(Vault::class)->opens($whole));
    }

    public function test_the_same_file_twice_is_stored_once_and_each_put_uses_its_own_key(): void
    {
        $plain = $this->pdf();
        $a = app(Vault::class)->put($plain);
        $b = app(Vault::class)->put($plain);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, StoredFile::query()->count());

        // Another file: another key, another header, so no nonce is ever used twice under one key.
        $c = app(Vault::class)->put($this->pdf('other'));
        $this->assertNotSame($a->wrapped_file_key, $c->wrapped_file_key);
        $this->assertNotSame($a->stream_header, $c->stream_header);
    }

    public function test_a_changed_byte_a_cut_file_and_a_wrong_key_all_fail_closed(): void
    {
        $plain = $this->pdf();
        $document = $this->document($plain);
        $stored = $document->storedFile;
        $path = Vault::store()->path($stored->encrypted_sha256);
        $original = (string) file_get_contents($path);

        // One byte changed.
        $changed = $original;
        $changed[40] = chr(ord($changed[40]) ^ 1);
        file_put_contents($path, $changed);
        $this->assertFalse(app(Vault::class)->opens($stored));
        $response = $this->get(route('taxes.documents.open', $document));
        $response->assertRedirect(route('taxes.documents.show', $document));
        $page = $this->get(route('taxes.documents.show', $document))->assertOk();
        $page->assertSeeText('This document can\'t be opened.', false);
        $page->assertSeeText(VaultException::CANT_OPEN, false);
        $page->assertDontSee(route('taxes.documents.open', $document), false);

        // Cut short (and so no longer its name's bytes either).
        file_put_contents($path, substr($original, 0, 30));
        $this->assertFalse(app(Vault::class)->opens($stored));

        // Its own bytes again, but under another install's key: nothing opens.
        file_put_contents($path, $original);
        $this->assertTrue(app(Vault::class)->opens($stored));
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        app(VaultKeys::class)->forget();
        $this->assertFalse(app(Vault::class)->opens($stored));
        $this->get(route('taxes.documents.open', $document))->assertRedirect(route('taxes.documents.show', $document));
        $this->get(route('taxes.documents.show', $document))->assertSeeText(VaultException::CANT_OPEN, false);
        $this->get(route('taxes.documents', ['year' => 2026]))->assertSeeText('Some documents can\'t be opened with this install\'s key.', false);

        // A new document is then stored under a new vault key, and opens.
        $other = $this->document($this->pdf('another'));
        $this->assertSame(2, VaultKey::query()->count());
        $this->assertTrue(app(Vault::class)->opens($other->storedFile));
    }

    public function test_a_wrapped_file_key_moved_to_another_row_does_not_open(): void
    {
        $a = app(Vault::class)->put($this->pdf('one'));
        $b = app(Vault::class)->put($this->pdf('two'));
        StoredFile::query()->whereKey($b->id)->update(['wrapped_file_key' => $a->wrapped_file_key, 'stream_header' => $a->stream_header]);

        $this->assertFalse(app(Vault::class)->opens($b->refresh()));
        $this->assertTrue(app(Vault::class)->opens($a->refresh()));
    }

    public function test_opening_sends_the_plain_file_with_safe_headers(): void
    {
        $plain = $this->pdf();
        $document = $this->document($plain);

        $response = $this->get(route('taxes.documents.open', $document))->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringEndsWith('; sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($plain, $response->streamedContent());
    }

    public function test_the_page_adds_a_document_and_says_each_refusal_in_the_field(): void
    {
        $this->get(route('taxes.documents', ['year' => 2027]))->assertOk()
            ->assertSee('No documents for 2027')
            ->assertSee('What the encryption does, and doesn')
            ->assertSee('Before your first document');

        $this->post(route('taxes.documents.store'), [
            'year' => 2027, 'title' => 'A statement', 'kind' => 'letter', 'from' => '', 'received_on' => '2027-01-03',
            'file' => UploadedFile::fake()->createWithContent('statement.pdf', $this->pdf()),
        ])->assertRedirect(route('taxes.documents', ['year' => 2027]));
        $this->assertSame(1, TaxDocument::query()->count());

        // A Word document, whatever its name says.
        $docx = $this->wordDocument();
        $this->from(route('taxes.documents', ['year' => 2027]))->post(route('taxes.documents.store'), [
            'year' => 2027, 'title' => 'A letter', 'kind' => 'letter',
            'file' => UploadedFile::fake()->createWithContent('letter.pdf', $docx),
        ])->assertSessionHasErrors(['file' => 'This file is a Word document. Keep accepts PDF, JPEG, PNG or WebP.']);

        // Over 10 MB.
        $this->post(route('taxes.documents.store'), [
            'year' => 2027, 'title' => 'Big', 'kind' => 'other',
            'file' => UploadedFile::fake()->createWithContent('big.pdf', '%PDF-1.4'.str_repeat('x', 10485761)),
        ])->assertSessionHasErrors(['file' => 'This file is 10.1 MB. A document can be up to 10 MB.']);
        $this->assertSame(1, TaxDocument::query()->count());

        // The page after a request refused for its size (bootstrap/app.php sends it here).
        $this->get(route('taxes.documents', ['year' => 2027, 'too_large' => 14889779]))
            ->assertSee('File: This file is 14.2 MB. A document can be up to 10 MB.');
    }

    public function test_removing_waits_thirty_days_and_remove_now_deletes_the_file(): void
    {
        $document = $this->document($this->pdf());
        $hash = $document->storedFile->encrypted_sha256;

        $this->post(route('taxes.documents.remove', $document))->assertRedirect();
        $this->assertNotNull($document->refresh()->removed_at);
        $this->assertTrue(Vault::store()->has($hash));
        $this->get(route('taxes.documents', ['year' => 2026]))->assertSeeText('Removed', false)->assertSee('Bring back');

        $this->post(route('taxes.documents.restore', $document))->assertRedirect();
        $this->assertNull($document->refresh()->removed_at);

        $this->get(route('taxes.documents.delete', $document))->assertOk()->assertSeeText('This can\'t be undone.', false);
        $this->delete(route('taxes.documents.destroy', $document))->assertRedirect();
        $this->assertNull(TaxDocument::query()->find($document->id));
        $this->assertFalse(Vault::store()->has($hash));
        $this->assertSame(0, StoredFile::query()->count());
    }

    public function test_copy_last_years_list_makes_expected_rows_ticked_off_by_their_file(): void
    {
        $this->document($this->pdf(), ['tax_year' => 2026]);
        $this->post(route('taxes.documents.copy'), ['year' => 2027])->assertRedirect(route('taxes.documents', ['year' => 2027]));

        $expected = TaxDocument::query()->where('tax_year', 2027)->sole();
        $this->assertTrue($expected->expected);
        $this->assertNull($expected->stored_file_id);
        $this->get(route('taxes.documents', ['year' => 2027]))->assertSeeText('Expected, no file yet', false);

        $this->post(route('taxes.documents.file', $expected), ['file' => UploadedFile::fake()->createWithContent('w.pdf', $this->pdf('2027'))])->assertRedirect();
        $expected->refresh();
        $this->assertFalse($expected->expected);
        $this->assertNotNull($expected->stored_file_id);

        // Copying again copies nothing already listed.
        $this->assertSame(0, app(DocumentService::class)->copyLastYear(2027));
    }

    /** The start of a .docx: a ZIP whose parts name word/document.xml. Made here, never a real document. */
    private function wordDocument(): string
    {
        return "PK\x03\x04".str_repeat("\x00", 26).'[Content_Types].xml'."PK\x03\x04".str_repeat("\x00", 26).'word/document.xml';
    }
}

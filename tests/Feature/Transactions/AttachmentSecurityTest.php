<?php

namespace Tests\Feature\Transactions;

use Anvil\Platform\Http\Middleware\SecureResponseHeaders;
use App\Attachments\AttachmentService;
use App\Attachments\AttachmentType;
use App\Models\Attachment;
use App\Models\Transaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.4, step 10 (X15): uploaded files are handled as untrusted. Type and
 * size are checked on the server from the bytes (the name and the browser's
 * type are never believed); files are stored outside the web root under names
 * the app makes (their SHA-256); a file is served only through the
 * controller, to someone signed in, under its own transaction; pictures inline
 * and a PDF always as a download, with "nosniff" and the app's strict
 * Content-Security-Policy, sandboxed besides.
 */
class AttachmentSecurityTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_picture_is_shown_inline_with_nosniff_and_the_strict_policy(): void
    {
        $transaction = $this->transaction();
        $row = app(AttachmentService::class)->add($transaction, 'costco-receipt.png', $this->receiptPng());

        $response = $this->get(route('transactions.attachments.show', [$transaction, $row]))->assertOk();

        $response->assertHeader('Content-Type', 'image/png');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('inline; filename=costco-receipt.png', $response->headers->get('Content-Disposition'));
        $this->assertSame(SecureResponseHeaders::policy().'; sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($this->storedBytes($row->sha256), $response->streamedContent(), 'decrypted as it is sent');
        $this->assertSame($row->sha256, hash('sha256', $response->streamedContent()));
    }

    public function test_a_pdf_is_always_a_download_never_shown_in_the_page(): void
    {
        $transaction = $this->transaction();
        $row = app(AttachmentService::class)->add($transaction, 'kettle-warranty.pdf', $this->receiptPdf());

        $response = $this->get(route('transactions.attachments.show', [$transaction, $row]))->assertOk();

        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('attachment; filename=kettle-warranty.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringEndsWith('; sandbox', (string) $response->headers->get('Content-Security-Policy'));

        // A row whose type was changed by hand to something else is still never inline, and never served as it.
        Attachment::query()->whereKey($row->id)->update(['media_type' => 'text/html']);
        $response = $this->get(route('transactions.attachments.show', [$transaction, $row]))->assertOk();
        $response->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_a_file_is_found_only_under_its_own_transaction_and_only_when_signed_in(): void
    {
        $mine = $this->transaction();
        $other = $this->typed($mine->account, '2026-10-20', '-12.00', 'Hardware store');
        $row = app(AttachmentService::class)->add($mine, 'receipt.pdf', $this->receiptPdf());

        // Under another transaction's address: not found, whichever action.
        $this->get(route('transactions.attachments.show', [$other, $row]))->assertNotFound();
        $this->get(route('transactions.attachments.remove', [$other, $row]))->assertNotFound();
        $this->delete(route('transactions.attachments.destroy', [$other, $row]))->assertNotFound();
        $this->get('/transactions/'.$mine->id.'/attachments/999')->assertNotFound();
        $this->get('/transactions/'.$mine->id.'/attachments/'.$row->sha256)->assertNotFound();
        $this->assertNotNull($row->fresh());

        // Signed out: the sign-in page, nothing served, nothing added.
        Auth::logout();
        $this->get(route('transactions.attachments.show', [$mine, $row]))->assertRedirect(route('login'));
        $this->post(route('transactions.attachments.store', $mine), ['file' => UploadedFile::fake()->createWithContent('x.pdf', $this->receiptPdf('X'))])->assertRedirect(route('login'));
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_files_are_stored_outside_the_web_root_under_names_the_app_makes(): void
    {
        $transaction = $this->transaction();
        $row = app(AttachmentService::class)->add($transaction, '../../public/evil.pdf', $this->receiptPdf());

        // From Keep 0.6 in the vault, encrypted, named by the SHA-256 of its encrypted bytes.
        $path = $this->storedPath($row->sha256);
        $this->assertFileExists($path);
        $this->assertSame(hash_file('sha256', $path), basename($path));
        $this->assertNotSame($row->sha256, basename($path));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', basename($path));
        $this->assertSame(realpath($this->dataDirectory().DIRECTORY_SEPARATOR.'vault'), realpath(dirname($path)));
        $this->assertStringStartsNotWith(realpath(public_path()), realpath($path));
        $this->assertFileDoesNotExist(public_path('evil.pdf'));

        // The name is only ever text: its folders are dropped.
        $this->assertSame('evil.pdf', $row->original_name);
    }

    public function test_names_are_cleaned_and_shown_escaped(): void
    {
        $transaction = $this->transaction();
        $row = app(AttachmentService::class)->add($transaction, "C:\\Users\\someone\\<img src=x onerror=alert(1)>\x07\r\n \"cafe\u{301}\".pdf", $this->receiptPdf());

        // Folders, control characters and double quotes are gone; the rest is only text.
        $this->assertSame("<img src=x onerror=alert(1)> 'cafe\u{301}'.pdf", $row->original_name);

        $page = $this->get(route('transactions.edit', $transaction))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $page);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $page);

        $response = $this->get(route('transactions.attachments.show', [$transaction, $row]))->assertOk();
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment; filename=', $disposition);
        $this->assertStringContainsString("filename*=utf-8''", $disposition);
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $disposition);
    }

    public function test_the_type_the_browser_sends_is_never_believed(): void
    {
        $transaction = $this->transaction();

        // Real PDF bytes sent as a picture: kept as what the bytes are.
        $this->post(route('transactions.attachments.store', $transaction), ['file' => UploadedFile::fake()->createWithContent('warranty.pdf', $this->receiptPdf())->mimeType('image/png')])
            ->assertSessionHasNoErrors();
        $this->assertSame(AttachmentType::PDF, Attachment::query()->sole()->media_type);

        // A web page sent as a PNG with a PNG's name: refused.
        $this->post(route('transactions.attachments.store', $transaction), ['file' => UploadedFile::fake()->createWithContent('photo.png', '<html><script>alert(1)</script>')->mimeType('image/png')])
            ->assertSessionHasErrors('file');
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_a_file_gone_from_the_data_folder_is_said_plainly(): void
    {
        $transaction = $this->transaction();
        $row = app(AttachmentService::class)->add($transaction, 'receipt.pdf', $this->receiptPdf());

        file_put_contents($this->storedPath($row->sha256), 'damaged');
        $this->get(route('transactions.attachments.show', [$transaction, $row]))
            ->assertRedirect(route('transactions.edit', $transaction).'#files')
            ->assertSessionHasErrors(['form' => 'receipt.pdf is damaged in the data folder: its bytes no longer match. Restore a backup to bring it back, or remove it.']);

        unlink($this->storedPath($row->sha256));
        $this->get(route('transactions.attachments.show', [$transaction, $row]))
            ->assertSessionHasErrors(['form' => 'receipt.pdf is missing from the data folder. Restore a backup to bring it back, or remove it.']);
    }

    public function test_the_page_keeps_the_strict_policy(): void
    {
        $transaction = $this->transaction();
        app(AttachmentService::class)->add($transaction, 'receipt.png', $this->receiptPng());

        $response = $this->get(route('transactions.edit', $transaction))->assertOk();
        $this->assertSame(SecureResponseHeaders::policy(), $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<img', (string) preg_replace('/<img class="brand-icon"[^>]*>/', '', $response->getContent()), 'no picture is put in the page');
        $this->assertStringNotContainsString('style="', $response->getContent());
    }

    private function transaction(): Transaction
    {
        return $this->typed($this->account('Everyday Checking', opening: '1000.00', on: '2026-09-30'), '2026-10-18', '-213.58', 'Costco');
    }
}

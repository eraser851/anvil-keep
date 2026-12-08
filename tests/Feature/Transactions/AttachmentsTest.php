<?php

namespace Tests\Feature\Transactions;

use App\Attachments\AttachmentService;
use App\Attachments\AttachmentType;
use App\Attachments\CleanImage;
use App\History\Action;
use App\History\History;
use App\Models\Attachment;
use App\Models\Import;
use App\Models\Transaction;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use App\Transactions\TransferService;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.4, step 10 (X15; mockups XM34 to XM37): files kept with a
 * transaction. The transaction's page lists them ("No files", or each with
 * type, size and date); a file is attached through a plain file field, its
 * type read from its bytes; pictures are drawn again without their hidden
 * data; the same bytes are stored once; wrong type, too large and too many are
 * refused with the reason; Remove asks first; and deleting a transaction or
 * undoing an import takes its files with it, after saying so.
 */
class AttachmentsTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_a_transaction_with_no_files_and_the_plain_file_field(): void
    {
        $transaction = $this->costco();

        $x = $this->xpath($this->htmlDocument($this->get(route('transactions.edit', $transaction))->assertOk()->getContent()));
        $panel = $x->query('//section[@aria-labelledby="files"]')->item(0);
        $this->assertNotNull($panel);
        $this->assertStringContainsString('No files yet', $panel->textContent);
        $this->assertStringContainsString('No files.', $panel->textContent);
        $form = $x->query('.//form[@enctype="multipart/form-data"][@method="post"]', $panel)->item(0);
        $this->assertSame(route('transactions.attachments.store', $transaction), $form->getAttribute('action'));
        $this->assertSame(1, $x->query('.//input[@type="file"][@name="file"][@id="att"]', $form)->length);
        $this->assertSame(0, $x->query('.//script', $panel)->length, 'no script needed');
        $this->assertStringContainsString('PDF, JPEG, PNG or WebP; up to 10 MB each and 10 per transaction.', $panel->textContent);
    }

    public function test_three_files_are_attached_and_listed_as_the_sheet_shows(): void
    {
        $transaction = $this->costco();
        $jpeg = $this->receiptJpegWithGps();
        $png = $this->receiptPng();
        $pdf = $this->receiptPdf();

        foreach ([['costco-receipt.jpg', $jpeg], ['costco-receipt-back.png', $png], ['kettle-warranty.pdf', $pdf]] as [$name, $bytes]) {
            $this->post(route('transactions.attachments.store', $transaction), ['file' => UploadedFile::fake()->createWithContent($name, $bytes)])
                ->assertRedirect(route('transactions.edit', $transaction).'#files')
                ->assertSessionHas('status', 'Attached '.$name.'.');
        }

        $rows = Attachment::query()->orderBy('id')->get();
        $this->assertSame(['costco-receipt.jpg', 'costco-receipt-back.png', 'kettle-warranty.pdf'], $rows->pluck('original_name')->all());
        $this->assertSame([AttachmentType::JPEG, AttachmentType::PNG, AttachmentType::PDF], $rows->pluck('media_type')->all());
        $this->assertSame([1, 1, 1], $rows->pluck('added_by')->all());

        foreach ($rows as $row) {
            $stored = (string) file_get_contents($this->storedPath($row->sha256));
            $this->assertSame(hash('sha256', $stored), $row->sha256, 'named by the SHA-256 of what is stored');
            $this->assertSame(strlen($stored), $row->size_bytes);
        }

        // The PDF is kept exactly as it was.
        $this->assertSame($pdf, file_get_contents($this->storedPath($rows[2]->sha256)));

        $page = $this->get(route('transactions.edit', $transaction))->assertOk();
        $x = $this->xpath($this->htmlDocument($page->getContent()));
        $panel = $x->query('//section[@aria-labelledby="files"]')->item(0);
        $text = (string) preg_replace('/\s+/', ' ', $panel->textContent);
        $this->assertStringContainsString('3 files', $text);
        $this->assertStringContainsString('JPEG · '.$rows[0]->size().' · added today', $text);
        $this->assertStringContainsString('Kept as it is. A PDF is always downloaded, never shown in the page.', $text);
        $this->assertSame(3, $x->query('.//ul[@class="attach-list"]/li', $panel)->length);
        $this->assertSame(['Open costco-receipt.jpg', 'Open costco-receipt-back.png', 'Download kettle-warranty.pdf'], array_map(
            fn ($a): string => trim((string) preg_replace('/\s+/', ' ', $a->textContent)),
            iterator_to_array($x->query('.//a[contains(@class, "button")]', $panel)),
        ));
        $this->assertSame(3, $x->query('.//a[starts-with(normalize-space(.), "Remove")]', $panel)->length);

        // Each add is in the transaction's history.
        $this->assertSame(3, History::of('transaction', $transaction->id)->where('action', Action::ATTACHMENT_ADDED)->count());
        $page->assertSee('Attached kettle-warranty.pdf (PDF, '.$rows[2]->size().').', false)
            ->assertSee('Attached costco-receipt.jpg (JPEG, '.$rows[0]->size().', drawn again without its hidden data).', false);
    }

    public function test_a_phone_photos_gps_position_and_other_hidden_data_are_gone(): void
    {
        $transaction = $this->costco();
        $given = $this->receiptJpegWithGps();
        $this->assertStringContainsString("Exif\x00\x00", $given);
        $this->assertStringContainsString('made-up camera comment', $given);

        $row = app(AttachmentService::class)->add($transaction, 'costco-receipt.jpg', $given);
        $stored = (string) file_get_contents($this->storedPath($row->sha256));

        $this->assertStringStartsWith("\xFF\xD8\xFF", $stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString('made-up camera comment', $stored);
        $this->assertSame([], $this->jpegMarkersBeforeScan($stored, fn (int $m): bool => ($m >= 0xE1 && $m <= 0xEF) || $m === 0xFE), 'no APP1 to APP15 and no comment');
        $this->assertSame([64, 32], array_slice(getimagesizefromstring($stored), 0, 2), 'the same size in pixels');

        // A PNG's text chunks go too; a WebP is drawn again as a WebP.
        $png = app(AttachmentService::class)->add($transaction, 'back.png', $this->receiptPng());
        $storedPng = (string) file_get_contents($this->storedPath($png->sha256));
        $this->assertStringNotContainsString('made-up hidden note', $storedPng);
        $this->assertStringNotContainsString('tEXt', $storedPng);
        $this->assertSame([40, 60], array_slice(getimagesizefromstring($storedPng), 0, 2));

        $webp = app(AttachmentService::class)->add($transaction, 'note.webp', $this->receiptWebp());
        $this->assertSame(AttachmentType::WEBP, $webp->media_type);
        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring((string) file_get_contents($this->storedPath($webp->sha256)))[2]);
    }

    public function test_a_photo_taken_sideways_is_turned_upright_before_its_flag_is_dropped(): void
    {
        $transaction = $this->costco();
        $given = $this->receiptJpegWithGps(6, 64, 32);
        $this->assertSame(6, CleanImage::orientation($given));

        $row = app(AttachmentService::class)->add($transaction, 'sideways.jpg', $given);
        $stored = (string) file_get_contents($this->storedPath($row->sha256));

        $this->assertSame([32, 64], array_slice(getimagesizefromstring($stored), 0, 2), 'turned a quarter to the right');
        $this->assertSame(1, CleanImage::orientation($stored));
    }

    public function test_the_same_file_is_stored_once_however_often_it_is_attached(): void
    {
        $costco = $this->costco();
        $other = $this->typed($costco->account, '2026-10-20', '-12.00', 'Hardware store');
        $pdf = $this->receiptPdf();

        $a = app(AttachmentService::class)->add($costco, 'warranty.pdf', $pdf);
        $b = app(AttachmentService::class)->add($other, 'same-warranty.pdf', $pdf);

        $this->assertSame($a->sha256, $b->sha256);
        $this->assertSame([$a->sha256], AttachmentService::store()->hashes());

        // On the same transaction, twice is refused.
        try {
            app(AttachmentService::class)->add($costco, 'again.pdf', $pdf);
            $this->fail('the same file twice on one transaction');
        } catch (KeepException $e) {
            $this->assertSame('again.pdf is already attached to this transaction, as warranty.pdf. Nothing was added.', $e->getMessage());
        }

        $this->assertSame(1, $costco->attachments()->count());
    }

    public function test_a_file_that_isnt_what_it_says_is_refused_with_the_reason(): void
    {
        $transaction = $this->costco();
        $url = route('transactions.attachments.store', $transaction);

        $this->post($url, ['file' => UploadedFile::fake()->createWithContent('receipt.pdf', $this->zipBytes())])
            ->assertRedirect(route('transactions.edit', $transaction).'#files')
            ->assertSessionHasErrors(['file' => "receipt.pdf isn't a PDF. Its contents are a ZIP archive, whatever its name says. Keep takes PDF, JPEG, PNG or WebP files. Nothing was added."]);

        // The type the browser sends is never believed: a PNG named and sent as a PDF.
        $this->post($url, ['file' => UploadedFile::fake()->createWithContent('scan.pdf', $this->receiptPng())->mimeType('application/pdf')])
            ->assertSessionHasErrors(['file' => "scan.pdf isn't a PDF. Its contents are a PNG picture, whatever its name says. Rename it to end in .png if that is what it is. Nothing was added."]);

        $refusals = [
            ['page.jpg', '<!DOCTYPE html><html><script>alert(1)</script></html>', "page.jpg isn't a JPEG picture. Its contents are a web page, whatever its name says."],
            ['drawing.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', "drawing.png isn't a PNG picture. Its contents are an SVG drawing, whatever its name says."],
            ['animation.gif', "GIF89a\x01\x00\x01\x00", 'animation.gif is a GIF picture. Keep takes PDF, JPEG, PNG or WebP files.'],
            ['notes.txt', $this->receiptPdf(), "notes.txt's name says it is a kind of file Keep doesn't take, but its contents are a PDF. Rename it to end in .pdf if that is what it is."],
            ['broken.jpg', "\xFF\xD8\xFF\xE0 not really a picture", 'broken.jpg starts like a JPEG picture but can\'t be read as one. It may be damaged.'],
            ['empty.pdf', '', 'empty.pdf is empty. Nothing was added.'],
        ];

        foreach ($refusals as [$name, $bytes, $message]) {
            try {
                app(AttachmentService::class)->add($transaction, $name, $bytes);
                $this->fail("{$name} was taken");
            } catch (KeepException $e) {
                $this->assertStringStartsWith($message, $e->getMessage());
            }
        }

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], AttachmentService::store()->hashes(), 'nothing stored');

        // The refusal shows on the page in the attach form, tied to the field (XM35).
        $this->post($url, ['file' => UploadedFile::fake()->createWithContent('receipt.pdf', $this->zipBytes())]);
        $x = $this->xpath($this->htmlDocument($this->get(route('transactions.edit', $transaction))->assertOk()->getContent()));
        $notice = $x->query('//form//div[@id="att-error"][@role="alert"]')->item(0);
        $this->assertSame("receipt.pdf isn't a PDF.", trim($x->query('./strong', $notice)->item(0)->textContent));
        $input = $x->query('//input[@id="att"]')->item(0);
        $this->assertSame(['true', 'att-error att-help'], [$input->getAttribute('aria-invalid'), $input->getAttribute('aria-describedby')]);
    }

    public function test_a_pdf_with_no_extension_is_named_for_what_it_is(): void
    {
        $row = app(AttachmentService::class)->add($this->costco(), 'scan', $this->receiptPdf());

        $this->assertSame(['scan.pdf', AttachmentType::PDF], [$row->original_name, $row->media_type]);
    }

    public function test_a_file_over_10_mb_is_refused(): void
    {
        $transaction = $this->costco();
        $big = '%PDF-1.4'.str_repeat('0', AttachmentService::MAX_BYTES);

        // Through the service (and the form, while the request itself is under the server's limit).
        try {
            app(AttachmentService::class)->add($transaction, 'statement-scan.pdf', $big);
            $this->fail('over 10 MB');
        } catch (KeepException $e) {
            $this->assertSame('statement-scan.pdf is 10 MB. The most for one file is 10 MB. Nothing was added.', $e->getMessage());
        }

        try {
            app(AttachmentService::class)->add($transaction, 'statement-scan.pdf', $big.str_repeat('0', 4500000));
            $this->fail('over 10 MB');
        } catch (KeepException $e) {
            $this->assertSame('statement-scan.pdf is 14 MB. The most for one file is 10 MB. Nothing was added.', $e->getMessage());
        }

        // A request over 10 MB is refused before anything runs (the platform's LimitRequestSize);
        // Keep sends the person back to the transaction, which says why (XM36).
        $this->withServerVariables(['CONTENT_LENGTH' => (string) (AttachmentService::MAX_BYTES + 4096)])
            ->post(route('transactions.attachments.store', $transaction), [])
            ->assertRedirect(route('transactions.edit', ['transaction' => $transaction->id, 'too_large' => 1]).'#files');
        $this->withServerVariables([])->get(route('transactions.edit', ['transaction' => $transaction->id, 'too_large' => 1]))->assertOk()
            ->assertSee('The file is larger than 10 MB.')->assertSee('The most for one file is 10 MB. Nothing was added.');

        // A file PHP itself refused for its size arrives with an error.
        $this->post(route('transactions.attachments.store', $transaction), ['file' => new UploadedFile($this->tempFile('x'), 'huge.pdf', null, UPLOAD_ERR_INI_SIZE, true)])
            ->assertSessionHasErrors('file');
        $this->assertStringStartsWith('The file is larger than this server accepts', session('errors')->first('file'));
        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_ten_files_is_the_most_one_transaction_holds(): void
    {
        $transaction = $this->costco();

        for ($i = 1; $i <= 10; $i++) {
            app(AttachmentService::class)->add($transaction, "page-{$i}.pdf", $this->receiptPdf("Page {$i}"));
        }

        // (The page is read before the session is asserted: asserting on the session ends its flash.)
        $this->post(route('transactions.attachments.store', $transaction), ['file' => UploadedFile::fake()->createWithContent('page-11.pdf', $this->receiptPdf('Page 11'))])
            ->assertRedirect(route('transactions.edit', $transaction).'#files');
        $this->get(route('transactions.edit', $transaction))->assertOk()->assertSee('10 files')
            ->assertSee('This transaction already has 10 files.')->assertSee('That is the most one transaction can hold. Remove one to add another.');
        $this->assertSame(10, $transaction->attachments()->count());
        $this->assertCount(10, AttachmentService::store()->hashes());

        $this->post(route('transactions.attachments.store', $transaction), ['file' => UploadedFile::fake()->createWithContent('page-11.pdf', $this->receiptPdf('Page 11'))])
            ->assertSessionHasErrors(['file' => 'This transaction already has 10 files. That is the most one transaction can hold. Remove one to add another.']);
    }

    public function test_only_one_real_file_is_taken(): void
    {
        $transaction = $this->costco();
        $url = route('transactions.attachments.store', $transaction);

        // A blank field (no file chosen) and a text field of the same name (Laravel 13.43: a file
        // replaces a blank input of the same name, so only the file is ever read).
        $this->post($url, [])->assertSessionHasErrors(['file' => 'Choose a file to attach.']);
        $this->post($url, ['file' => ''])->assertSessionHasErrors(['file' => 'Choose a file to attach.']);
        $this->post($url, ['file' => 'receipt.pdf'])->assertSessionHasErrors(['file' => 'Choose a file to attach.']);
        $this->post($url, ['file' => [
            UploadedFile::fake()->createWithContent('a.pdf', $this->receiptPdf('A')),
            UploadedFile::fake()->createWithContent('b.pdf', $this->receiptPdf('B')),
        ]])->assertSessionHasErrors(['file' => 'Attach one file at a time.']);

        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_remove_asks_first_then_removes_the_row_and_its_file(): void
    {
        $transaction = $this->costco();
        $other = $this->typed($transaction->account, '2026-10-20', '-12.00', 'Hardware store');
        $kept = app(AttachmentService::class)->add($transaction, 'warranty.pdf', $this->receiptPdf());
        $shared = app(AttachmentService::class)->add($other, 'warranty-copy.pdf', $this->receiptPdf());
        $photo = app(AttachmentService::class)->add($transaction, 'receipt.png', $this->receiptPng());

        $this->get(route('transactions.attachments.remove', [$transaction, $photo]))->assertOk()
            ->assertSee('Remove this file?')->assertSee('receipt.png')
            ->assertSee('deleted from the data folder, unless another transaction has the same file attached', false);
        $this->assertNotNull($photo->fresh(), 'asking removes nothing');

        $this->delete(route('transactions.attachments.destroy', [$transaction, $photo]))
            ->assertRedirect(route('transactions.edit', $transaction).'#files')->assertSessionHas('status', 'Removed receipt.png.');
        $this->assertNull($photo->fresh());
        $this->assertFalse(AttachmentService::store()->has($photo->sha256), 'a file no row uses is deleted');

        // A file another transaction still uses stays.
        $this->delete(route('transactions.attachments.destroy', [$transaction, $kept]));
        $this->assertTrue(AttachmentService::store()->has($shared->sha256));

        $this->assertSame(2, History::of('transaction', $transaction->id)->where('action', Action::ATTACHMENT_REMOVED)->count());
        $this->get(route('transactions.edit', $transaction))->assertSee('Removed the attachment receipt.png.', false);
    }

    public function test_deleting_a_transaction_asks_about_its_files_and_removes_them(): void
    {
        $transaction = $this->costco();
        $other = $this->typed($transaction->account, '2026-10-20', '-12.00', 'Hardware store');
        $photo = app(AttachmentService::class)->add($transaction, 'receipt.png', $this->receiptPng());
        $pdf = app(AttachmentService::class)->add($transaction, 'warranty.pdf', $this->receiptPdf());
        $copy = app(AttachmentService::class)->add($other, 'warranty.pdf', $this->receiptPdf());

        $this->get(route('transactions.delete', $transaction))->assertOk()
            ->assertSee('Delete this transaction and its 2 attachments?')
            ->assertSee('receipt.png and warranty.pdf are removed with it.')
            ->assertSee('Delete transaction and files');

        $this->delete(route('transactions.destroy', $transaction))->assertRedirect();

        $this->assertNull($transaction->fresh());
        $this->assertSame([$copy->id], Attachment::query()->pluck('id')->all());
        $this->assertFalse(AttachmentService::store()->has($photo->sha256));
        $this->assertTrue(AttachmentService::store()->has($pdf->sha256), 'still attached to the other transaction');

        $deleted = History::of('transaction', $transaction->id)->firstWhere('action', Action::TRANSACTION_DELETED);
        $this->assertSame(['receipt.png', 'warranty.pdf'], $deleted->old_values['attachments']);

        // Without files, the question is as before.
        $this->get(route('transactions.delete', $other))->assertOk()->assertSee('Delete this transaction and its attachment?');
        $copy->delete();
        $this->get(route('transactions.delete', $other))->assertOk()->assertSee('Delete this transaction?')->assertDontSee('attachment');
    }

    public function test_the_other_side_of_a_transfer_takes_its_files_when_it_goes(): void
    {
        $checking = $this->account('Checking');
        $savings = $this->account('Savings', on: '2026-01-31');
        $out = $this->typed($checking, '2026-10-04', '-400.00', 'To savings');
        app(TransferService::class)->markWithNewSide($out, $savings);
        $peer = Transaction::query()->where('account_id', $savings->id)->sole();
        $this->assertSame(Transaction::OTHER_SIDE, $peer->source);
        $file = app(AttachmentService::class)->add($peer, 'deposit-slip.png', $this->receiptPng());

        $this->get(route('transactions.delete', $out))->assertOk()->assertSee("The other side's 1 file goes with it too.", false);
        app(TransactionService::class)->delete($out->fresh());

        $this->assertSame(0, Attachment::query()->count());
        $this->assertFalse(AttachmentService::store()->has($file->sha256));
    }

    public function test_undoing_an_import_says_so_then_removes_the_files_of_what_it_removes(): void
    {
        $account = $this->account('Checking');
        $this->imports()->commit($this->ofx($account, [
            ['2026-10-02', '-54.20', 'GROCER', 'G1'],
            ['2026-10-03', '-9.99', 'STREAMING', 'S1'],
        ]));
        $import = Import::query()->sole();
        $grocer = Transaction::query()->where('amount_minor', -5420)->sole();
        $kept = $this->typed($account, '2026-10-05', '-3.00', 'Typed by hand');
        $photo = app(AttachmentService::class)->add($grocer, 'grocer.png', $this->receiptPng());
        $shared = app(AttachmentService::class)->add($grocer, 'warranty.pdf', $this->receiptPdf());
        app(AttachmentService::class)->add($kept, 'warranty.pdf', $this->receiptPdf());

        $this->get(route('imports.undo', $import))->assertOk()->assertSee('2 files are attached to them')
            ->assertSee('They are removed with their transactions, and deleted from the data folder unless another transaction uses the same file.');

        $this->post(route('imports.undo.store', $import))->assertRedirect();

        $this->assertSame(['warranty.pdf'], Attachment::query()->pluck('original_name')->all());
        $this->assertFalse(AttachmentService::store()->has($photo->sha256));
        $this->assertTrue(AttachmentService::store()->has($shared->sha256), 'the typed transaction still has it');
        $this->assertSame(2, History::of('import', $import->id)->firstWhere('action', Action::IMPORT_UNDONE)->new_values['attachments_removed']);
    }

    public function test_a_file_that_cant_be_saved_with_its_row_is_not_left_behind(): void
    {
        // A transaction that is gone by the time the row is written (deleted meanwhile): the
        // database refuses the row, so the file stored for it goes too.
        $transaction = $this->costco();
        $transaction->id = 999999;

        try {
            app(AttachmentService::class)->add($transaction, 'orphan.pdf', $this->receiptPdf());
            $this->fail('a row for a transaction that is not there');
        } catch (QueryException) {
            // The foreign key refused it.
        }

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], AttachmentService::store()->hashes());
    }

    // ---------------------------------------------------------------------

    private function costco(): Transaction
    {
        $account = $this->account('Everyday Checking', opening: '1000.00', on: '2026-09-30');

        return $this->typed($account, '2026-10-18', '-213.58', 'Costco');
    }

    /** @return list<int> the markers of a JPEG's segments before its scan that $match picks */
    private function jpegMarkersBeforeScan(string $jpeg, callable $match): array
    {
        $found = [];
        $offset = 2;

        while ($offset + 4 <= strlen($jpeg) && $jpeg[$offset] === "\xFF") {
            $marker = ord($jpeg[$offset + 1]);

            if ($marker === 0xDA) {
                break;
            }

            if ($match($marker)) {
                $found[] = $marker;
            }

            $offset += 2 + (int) unpack('n', substr($jpeg, $offset + 2, 2))[1];
        }

        return $found;
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'keep-upload-');
        file_put_contents($path, $contents);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return $path;
    }
}

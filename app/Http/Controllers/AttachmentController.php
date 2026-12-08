<?php

namespace App\Http\Controllers;

use Anvil\Platform\Http\Middleware\SecureResponseHeaders;
use Anvil\Platform\Support\UploadLimits;
use App\Attachments\AttachmentService;
use App\Attachments\AttachmentType;
use App\Models\Attachment;
use App\Models\Transaction;
use App\Support\KeepException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Files kept with a transaction (Keep 0.4, X15; mockups XM34 to XM37), on the
 * transaction's page: attach one (a plain file field, no script), open a
 * picture, download a PDF, and remove one after a page that asks first.
 *
 * Every address is under the transaction's, and a file is served only for the
 * transaction it belongs to (anything else is "Page not found"), to someone
 * signed in to this household, from the data folder through this controller:
 * pictures inline, a PDF always as a download, with the type Keep read from
 * the bytes, "nosniff" and a Content-Security-Policy that also sandboxes it.
 */
class AttachmentController extends Controller
{
    public function __construct(private readonly AttachmentService $attachments) {}

    public function store(Request $request, Transaction $transaction): RedirectResponse
    {
        $back = redirect()->to(route('transactions.edit', $transaction).'#files');

        // Only the file itself is read (Request::file), never a text field of the same name,
        // and one file at a time.
        $file = $request->file('file');

        if (is_array($file)) {
            return $back->withErrors(['file' => 'Attach one file at a time.']);
        }

        if (! $file instanceof UploadedFile) {
            return $back->withErrors(['file' => 'Choose a file to attach.']);
        }

        if (! $file->isValid()) {
            return $back->withErrors(['file' => in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'The file is larger than this server accepts ('.(app(UploadLimits::class)->human() ?? 'no fixed size').'), so nothing was added. The most for one file is 10 MB.'
                : 'The file did not arrive. Try choosing it again. Nothing was added.']);
        }

        $bytes = (string) @file_get_contents((string) $file->getRealPath());

        try {
            $attachment = $this->attachments->add($transaction, (string) $file->getClientOriginalName(), $bytes);
        } catch (KeepException $e) {
            return $back->withErrors(['file' => $e->getMessage()]);
        }

        return $back->with('status', 'Attached '.$attachment->original_name.'.')
            ->with('status_detail', $attachment->isImage() ? 'It was drawn again without its hidden data, such as where a phone took it.' : 'A PDF is kept as it is, and always downloaded.');
    }

    /** A picture, shown in the browser; a PDF, always downloaded. */
    public function show(Transaction $transaction, Attachment $attachment): BinaryFileResponse|RedirectResponse
    {
        $this->belongs($transaction, $attachment);
        $store = AttachmentService::store();

        if (! $store->matches($attachment->sha256)) {
            return redirect()->to(route('transactions.edit', $transaction).'#files')->withErrors(['form' => $store->has($attachment->sha256)
                ? $attachment->original_name.' is damaged in the data folder: its bytes no longer match. Restore a backup to bring it back, or remove it.'
                : $attachment->original_name.' is missing from the data folder. Restore a backup to bring it back, or remove it.']);
        }

        $inline = $attachment->isImage();
        $type = in_array($attachment->media_type, AttachmentType::ALL, true) ? $attachment->media_type : 'application/octet-stream';
        $response = new BinaryFileResponse($store->path($attachment->sha256), 200, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // The app's own strict policy, and the file in a sandbox of its own besides.
            'Content-Security-Policy' => SecureResponseHeaders::policy().'; sandbox',
        ], false, null, false, false);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $attachment->original_name,
            self::fallbackName($attachment->original_name),
        ));

        return $response;
    }

    public function confirmRemove(Transaction $transaction, Attachment $attachment): View
    {
        $this->belongs($transaction, $attachment);
        $transaction->load('account');

        return view('transactions.attachment-remove', ['transaction' => $transaction, 'attachment' => $attachment]);
    }

    public function destroy(Transaction $transaction, Attachment $attachment): RedirectResponse
    {
        $this->belongs($transaction, $attachment);
        $name = $attachment->original_name;
        $this->attachments->remove($attachment);

        return redirect()->to(route('transactions.edit', $transaction).'#files')->with('status', 'Removed '.$name.'.')
            ->with('status_detail', 'The change history keeps a record of it.');
    }

    private function belongs(Transaction $transaction, Attachment $attachment): void
    {
        abort_unless($attachment->transaction_id === $transaction->id, 404);
    }

    /** The name in plain ASCII letters, for browsers that don't read the UTF-8 one. */
    private static function fallbackName(string $name): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $ascii = trim($ascii, ' ._');

        return $ascii === '' ? 'attachment' : $ascii;
    }
}

<?php

namespace App\Vault;

use Anvil\Platform\Http\Middleware\SecureResponseHeaders;
use App\Attachments\AttachmentType;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file sent from the vault (an attachment or a tax document), decrypted
 * as it is sent and never written to disk. The caller has checked it opens
 * first (Vault::check()), so a file that can't be opened sends nothing.
 *
 * The headers are those 0.4's attachments had: the type read from the bytes
 * when it was added, nosniff, never cached, the app's strict policy with a
 * sandbox of its own, a picture shown in the browser and a PDF downloaded.
 */
final class FileResponse
{
    /**
     * @param  callable(callable(string): void): void  $stream  sends the plain bytes to the sink it is given
     */
    public static function make(string $name, string $mediaType, int $bytes, callable $stream, ?bool $inline = null): StreamedResponse
    {
        $type = in_array($mediaType, AttachmentType::ALL, true) ? $mediaType : 'application/octet-stream';
        $inline ??= AttachmentType::isImage($type);

        $response = new StreamedResponse(static function () use ($stream): void {
            $stream(static function (string $chunk): void {
                echo $chunk;
                flush();
            });
        }, 200, [
            'Content-Type' => $type,
            'Content-Length' => (string) $bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // The app's own strict policy, and the file in a sandbox of its own besides.
            'Content-Security-Policy' => SecureResponseHeaders::policy().'; sandbox',
        ]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $name,
            self::fallbackName($name),
        ));

        return $response;
    }

    /** The name in plain ASCII letters, for browsers that don't read the UTF-8 one. */
    public static function fallbackName(string $name, string $otherwise = 'attachment'): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $ascii = trim($ascii, ' ._');

        return $ascii === '' ? $otherwise : $ascii;
    }
}

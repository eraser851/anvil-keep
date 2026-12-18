<?php

namespace App\Attachments;

/**
 * The four kinds of file Keep keeps with a transaction (Keep 0.4, X15): PDF,
 * JPEG, PNG and WebP. What a file is comes from its first bytes, never from its
 * name or the type the browser sent with it; the name's extension only has to
 * agree with what the bytes are.
 */
final class AttachmentType
{
    public const PDF = 'application/pdf';

    public const JPEG = 'image/jpeg';

    public const PNG = 'image/png';

    public const WEBP = 'image/webp';

    /** Every kind Keep takes, in the order the pages name them. */
    public const ALL = [self::PDF, self::JPEG, self::PNG, self::WEBP];

    /** File name extensions, by the kind they say a file is. */
    private const EXTENSIONS = [
        'pdf' => self::PDF,
        'jpg' => self::JPEG,
        'jpeg' => self::JPEG,
        'jpe' => self::JPEG,
        'jfif' => self::JPEG,
        'png' => self::PNG,
        'webp' => self::WEBP,
    ];

    /** The kind the bytes are, or null when they are none of the four. */
    public static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, '%PDF-') => self::PDF,
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::JPEG,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::PNG,
            strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => self::WEBP,
            default => null,
        };
    }

    /** The kind a file's name says it is, or null when its extension is none of Keep's (or it has none). */
    public static function fromName(string $name): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return self::EXTENSIONS[$extension] ?? null;
    }

    /** Whether the name has an extension at all. */
    public static function hasExtension(string $name): bool
    {
        return pathinfo($name, PATHINFO_EXTENSION) !== '';
    }

    public static function isImage(string $type): bool
    {
        return in_array($type, [self::JPEG, self::PNG, self::WEBP], true);
    }

    /** "PDF", "JPEG", "PNG" or "WebP". */
    public static function label(string $type): string
    {
        return match ($type) {
            self::PDF => 'PDF',
            self::JPEG => 'JPEG',
            self::PNG => 'PNG',
            self::WEBP => 'WebP',
            default => 'file',
        };
    }

    /** The extension a file of this kind is given when its name has none. */
    public static function extension(string $type): string
    {
        return match ($type) {
            self::PDF => 'pdf',
            self::JPEG => 'jpg',
            self::PNG => 'png',
            default => 'webp',
        };
    }

    /** "a PDF", "a JPEG picture": what a name says a file is, for a sentence. */
    public static function withArticle(string $type): string
    {
        return match ($type) {
            self::PDF => 'a PDF',
            self::JPEG => 'a JPEG picture',
            self::PNG => 'a PNG picture',
            default => 'a WebP picture',
        };
    }

    /**
     * What bytes that are none of the four look like, in words, for the
     * refusal: "a ZIP archive". Only the commonest kinds are named; anything
     * else is "a kind of file Keep doesn't take".
     */
    public static function describe(string $bytes): string
    {
        $start = substr($bytes, 0, 512);
        $text = ltrim(strtolower($start), "\xEF\xBB\xBF \t\r\n");

        return match (true) {
            // Office files are ZIP archives; the part each kind always has names it (Keep 0.6, mockup documents-wrong-type).
            str_starts_with($start, "PK\x03\x04") && str_contains($bytes, 'word/document.xml') => 'a Word document',
            str_starts_with($start, "PK\x03\x04") && str_contains($bytes, 'xl/workbook.xml') => 'an Excel workbook',
            str_starts_with($start, "PK\x03\x04") && str_contains($bytes, 'ppt/presentation.xml') => 'a PowerPoint presentation',
            str_starts_with($start, "PK\x03\x04"), str_starts_with($start, "PK\x05\x06") => 'a ZIP archive',
            str_starts_with($start, 'GIF87a'), str_starts_with($start, 'GIF89a') => 'a GIF picture',
            str_starts_with($start, 'BM') && strlen($start) >= 14 => 'a BMP picture',
            str_starts_with($start, "II*\x00"), str_starts_with($start, "MM\x00*") => 'a TIFF picture',
            strlen($start) >= 12 && substr($start, 4, 4) === 'ftyp' && in_array(substr($start, 8, 4), ['heic', 'heix', 'mif1', 'msf1', 'heim', 'heis', 'hevc'], true) => 'a HEIC picture',
            strlen($start) >= 12 && substr($start, 4, 4) === 'ftyp' && in_array(substr($start, 8, 4), ['avif', 'avis'], true) => 'an AVIF picture',
            strlen($start) >= 12 && substr($start, 4, 4) === 'ftyp' => 'a video',
            str_starts_with($start, 'MZ'), str_starts_with($start, "\x7FELF") => 'a program',
            str_starts_with($start, "\xD0\xCF\x11\xE0") => 'an old Office document',
            str_starts_with($start, "\x1F\x8B") => 'a compressed (gzip) file',
            str_starts_with($start, 'Rar!') => 'a RAR archive',
            str_starts_with($start, "7z\xBC\xAF") => 'a 7-Zip archive',
            str_starts_with($text, '<svg') || (str_starts_with($text, '<?xml') && str_contains($text, '<svg')) => 'an SVG drawing',
            str_starts_with($text, '<!doctype html') || str_starts_with($text, '<html') => 'a web page',
            $start !== '' && preg_match('//u', $start) === 1 && ! preg_match('/[\x00-\x08\x0E-\x1F]/', $start) => 'plain text',
            default => 'a kind of file Keep doesn\'t take',
        };
    }
}

<?php

namespace App\Imports;

/**
 * Turns a file's bytes into UTF-8 text and says which encoding it was in.
 *
 * Banks write files in UTF-8 (sometimes with a byte-order mark), in UTF-16
 * (with a mark, from some spreadsheet exports), or in Windows-1252 (the old
 * Windows encoding that OFX 1.x files declare as CHARSET:1252). Bytes that
 * are not valid UTF-8 are read as Windows-1252, which gives every byte a
 * character, so nothing is dropped.
 */
final class TextEncoding
{
    /**
     * @return array{0: string, 1: string} the text in UTF-8, and the encoding's name
     */
    public static function decode(string $bytes): array
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $text = substr($bytes, 3);

            return mb_check_encoding($text, 'UTF-8')
                ? [$text, 'UTF-8 with a byte-order mark']
                : [self::fromWindows1252($text), 'Windows-1252'];
        }

        if (str_starts_with($bytes, "\xFF\xFE")) {
            return [(string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE'), 'UTF-16 (little-endian)'];
        }

        if (str_starts_with($bytes, "\xFE\xFF")) {
            return [(string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'), 'UTF-16 (big-endian)'];
        }

        // UTF-16 without a mark: every other byte is zero in plain English text.
        $sample = substr($bytes, 0, 200);
        if (strlen($sample) >= 4 && substr_count($sample, "\x00") >= strlen($sample) / 3) {
            $encoding = $sample[0] === "\x00" ? 'UTF-16BE' : 'UTF-16LE';

            return [(string) mb_convert_encoding($bytes, 'UTF-8', $encoding), 'UTF-16'];
        }

        if (preg_match('/[\x80-\xFF]/', $bytes) !== 1) {
            return [$bytes, 'plain ASCII'];
        }

        // Valid UTF-8 with letters beyond ASCII is almost never Windows-1252 by
        // chance, so it wins over an old header that still says CHARSET:1252.
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return [$bytes, 'UTF-8'];
        }

        return [self::fromWindows1252($bytes), 'Windows-1252'];
    }

    private static function fromWindows1252(string $bytes): string
    {
        return (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }
}

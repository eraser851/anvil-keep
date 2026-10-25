<?php

namespace App\Imports\Csv;

use App\Imports\ImportFileException;
use App\Imports\TextEncoding;

/**
 * Splits a CSV file into rows and cells, the way banks' and cards' exports
 * are written:
 * - the encoding: UTF-8 with or without a byte-order mark, UTF-16 with a mark
 *   (some spreadsheet exports), or Windows-1252;
 * - the separator: commas, semicolons, tabs or vertical bars, found from the
 *   file (the one that splits most rows into the same number of cells);
 * - quoted cells, with "" for a quote inside, separators and line breaks
 *   inside quotes, and a quote in the middle of an unquoted cell kept as
 *   written;
 * - Windows (CR LF), Unix (LF) and old Mac (CR) line ends;
 * - spreadsheet-style ="00123" cells, which become 00123;
 * - spaces around cells, which are trimmed.
 *
 * Rows are numbered from 1, blank rows included, so the numbers match what a
 * spreadsheet shows.
 */
final class CsvReader
{
    private const DELIMITERS = [',', ';', "\t", '|'];

    public function read(string $bytes): CsvFile
    {
        [$text, $encoding] = TextEncoding::decode($bytes);
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        if (trim($text) === '') {
            throw new ImportFileException('This file is empty.');
        }

        if (preg_match('/^\s*<(\?xml|ofx|!doctype|html)/i', $text) === 1 || stripos(substr($text, 0, 400), 'OFXHEADER') !== false) {
            throw new ImportFileException('This is not a CSV file. If it came from your bank as OFX or QFX, choose that kind of file instead.');
        }

        [$delimiter, $reason] = $this->delimiter($text);
        [$records, $unclosed] = $this->records($text, $delimiter);
        $notes = [];

        if ($unclosed) {
            $notes[] = 'A quoted cell is never closed, so Keep read it to the end of the file. Check the last rows.';
        }

        return new CsvFile($records, $delimiter, $reason, $encoding, $notes);
    }

    /**
     * The separator that splits the most rows into the same number (two or
     * more) of cells, and why.
     *
     * @return array{0: string, 1: string}
     */
    private function delimiter(string $text): array
    {
        $sample = implode("\n", array_slice(explode("\n", $text), 0, 60));
        $best = ',';
        $bestScore = [-1, 0];

        foreach (self::DELIMITERS as $candidate) {
            [$records] = $this->records($sample, $candidate);
            $widths = [];

            foreach ($records as $cells) {
                if ($cells !== []) {
                    $widths[] = count($cells);
                }
            }

            // The most rows that split into the same number of cells (two or
            // more), allowing one more for a separator some rows end with;
            // more cells wins a tie.
            $score = [0, 0];

            foreach (array_unique($widths) as $width) {
                if ($width < 2) {
                    continue;
                }

                $rows = count(array_filter($widths, static fn (int $w): bool => $w === $width || $w === $width + 1));
                $score = max($score, [$rows, $width]);
            }

            if ($score > $bestScore) {
                [$best, $bestScore] = [$candidate, $score];
            }
        }

        $name = match ($best) {
            ';' => 'semicolons',
            "\t" => 'tabs',
            '|' => 'vertical bars',
            default => 'commas',
        };

        return [$best, "The cells are separated by {$name}."];
    }

    /**
     * @return array{0: array<int, list<string>>, 1: bool} the rows by number, and whether a quote was left open
     */
    private function records(string $text, string $delimiter): array
    {
        $records = [];
        $cells = [];
        $cell = '';
        $quoted = false;
        $wasQuoted = false;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($quoted) {
                if ($char === '"') {
                    if (($text[$i + 1] ?? '') === '"') {
                        $cell .= '"';
                        $i++;
                    } else {
                        $quoted = false;
                    }
                } else {
                    $cell .= $char;
                }

                continue;
            }

            if ($char === '"' && trim($cell) === '' && ! $wasQuoted) {
                $quoted = true;
                $wasQuoted = true;
                $cell = '';

                continue;
            }

            if ($char === $delimiter) {
                $cells[] = self::clean($cell, $wasQuoted);
                [$cell, $wasQuoted] = ['', false];

                continue;
            }

            if ($char === "\n") {
                $cells[] = self::clean($cell, $wasQuoted);
                $records[] = $cells === [''] ? [] : $cells;
                [$cells, $cell, $wasQuoted] = [[], '', false];

                continue;
            }

            $cell .= $char;
        }

        if ($cell !== '' || $cells !== [] || $wasQuoted) {
            $cells[] = self::clean($cell, $wasQuoted);
            $records[] = $cells === [''] ? [] : $cells;
        }

        $numbered = [];

        foreach ($records as $index => $row) {
            $numbered[$index + 1] = $row;
        }

        return [$numbered, $quoted];
    }

    private static function clean(string $cell, bool $wasQuoted): string
    {
        $cell = trim($cell, " \t");

        // ="00123": a spreadsheet's way of keeping leading zeros.
        if (preg_match('/^="(.*)"$/s', $cell, $m) === 1) {
            $cell = $m[1];
        } elseif (! $wasQuoted && preg_match('/^=(\d+)$/', $cell, $m) === 1) {
            $cell = $m[1];
        }

        return trim($cell);
    }
}

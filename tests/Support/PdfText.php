<?php

namespace Tests\Support;

use RuntimeException;

/**
 * The text of each page of a PDF the app made with dompdf, for tests that
 * read a PDF as a person would (the running line, the footer, the words in
 * order), not only the HTML it was made from.
 *
 * Small on purpose, and only for dompdf's own output: objects in the clear
 * (no object streams), page content streams compressed with FlateDecode or
 * not, text shown with TJ or Tj as literal strings, in DejaVu Sans as UTF-16BE
 * (dompdf's Unicode fonts). A page's own content and every form XObject it
 * draws (dompdf draws the fixed header and footer that way) are read, in
 * order. Each BT … ET block becomes one line.
 */
final class PdfText
{
    /** @var array<int, string> object number => its body */
    private array $objects = [];

    private function __construct(string $pdf)
    {
        if (preg_match_all('/(?<![0-9])(\d+) 0 obj\b(.*?)endobj/s', $pdf, $m, PREG_SET_ORDER) === 0) {
            throw new RuntimeException('No objects: not a PDF this reader knows.');
        }

        foreach ($m as [, $number, $body]) {
            $this->objects[(int) $number] = $body;
        }
    }

    /**
     * Each page's lines, in page order.
     *
     * @return list<list<string>>
     */
    public static function pages(string $pdf): array
    {
        $reader = new self($pdf);

        return array_map(fn (int $page): array => $reader->pageLines($page), $reader->pageObjects());
    }

    /** @return list<int> */
    private function pageObjects(): array
    {
        foreach ($this->objects as $body) {
            if (preg_match('#/Type\s*/Catalog#', $body) === 1 && preg_match('#/Pages\s+(\d+) 0 R#', $body, $root) === 1) {
                return $this->kids((int) $root[1]);
            }
        }

        throw new RuntimeException('No catalog.');
    }

    /** @return list<int> */
    private function kids(int $node): array
    {
        $body = $this->objects[$node] ?? '';

        if (preg_match('#/Type\s*/Pages\b#', $body) !== 1) {
            return [$node];
        }

        preg_match('#/Kids\s*\[([^\]]*)\]#', $body, $k);
        preg_match_all('#(\d+) 0 R#', $k[1] ?? '', $refs);
        $pages = [];

        foreach ($refs[1] as $ref) {
            array_push($pages, ...$this->kids((int) $ref));
        }

        return $pages;
    }

    /** @return list<string> */
    private function pageLines(int $page): array
    {
        $body = $this->objects[$page];
        $refs = [];

        if (preg_match('#/Contents\s*\[([^\]]*)\]#', $body, $c) === 1) {
            preg_match_all('#(\d+) 0 R#', $c[1], $r);
            $refs = array_map('intval', $r[1]);
        } elseif (preg_match('#/Contents\s+(\d+) 0 R#', $body, $c) === 1) {
            $refs = [(int) $c[1]];
        }

        $lines = [];

        foreach ($refs as $ref) {
            array_push($lines, ...$this->streamLines($ref, 0));
        }

        return $lines;
    }

    /** @return list<string> */
    private function streamLines(int $object, int $depth): array
    {
        $body = $this->objects[$object] ?? '';

        if ($depth > 4 || preg_match('/stream\r?\n(.*)\r?\nendstream/s', $body, $s) !== 1) {
            return [];
        }

        $content = str_contains(substr($body, 0, (int) strpos($body, 'stream')), '/FlateDecode') ? (string) @gzuncompress($s[1]) : $s[1];
        $lines = [];

        // Text blocks and drawn XObjects, in the order they are drawn.
        preg_match_all('#BT\b(.*?)\bET\b|/(\w+)\s+Do\b#s', $content, $ops, PREG_SET_ORDER);

        foreach ($ops as $op) {
            if (($op[2] ?? '') !== '') {
                $ref = $this->xObject($object, $op[2]);

                if ($ref !== null) {
                    array_push($lines, ...$this->streamLines($ref, $depth + 1));
                }

                continue;
            }

            $text = '';
            preg_match_all('#\((?:\\\\.|[^\\\\)])*\)#s', $op[1], $strings);

            foreach ($strings[0] as $literal) {
                $text .= self::decode(substr($literal, 1, -1));
            }

            if ($text !== '') {
                $lines[] = $text;
            }
        }

        return $lines;
    }

    /** The object a resource name stands for, looked up in any XObject dictionary of the file. */
    private function xObject(int $from, string $name): ?int
    {
        foreach ($this->objects as $body) {
            if (preg_match('#/XObject\s*<<([^>]*)>>#', $body, $x) === 1 && preg_match('#/'.preg_quote($name, '#').'\s+(\d+) 0 R#', $x[1], $r) === 1) {
                return (int) $r[1];
            }
        }

        return null;
    }

    private static function decode(string $literal): string
    {
        $bytes = preg_replace_callback('#\\\\([0-7]{1,3}|.)#s', static function (array $m): string {
            $c = $m[1];

            return match (true) {
                ctype_digit($c) => chr(octdec($c) & 0xFF),
                $c === 'n' => "\n",
                $c === 'r' => "\r",
                $c === 't' => "\t",
                $c === 'b' => "\x08",
                $c === 'f' => "\f",
                default => $c,
            };
        }, $literal);

        // dompdf writes DejaVu text as UTF-16BE; a base-font string is single bytes.
        if (strlen($bytes) % 2 === 0 && preg_match('/^(?:\x00[\x00-\xFF]|[\x01-\xFF][\x00-\xFF])*$/s', $bytes) === 1 && str_contains($bytes, "\x00")) {
            return (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        }

        return $bytes;
    }
}

<?php

/*
 * The five small PDF documents of the Keep 0.6 fixture's vault
 * (KEEP_0.6_PLAN.md, section H: "five small synthetic PDFs made by the test,
 * never a real document, one per kind").
 *
 * Each is a one-page PDF 1.4 file with a text layer and nothing else: no
 * image, no font file (the standard Helvetica), no date of making, so the
 * same document always has the same bytes and SHA-256. Every page says in
 * its first line that it is a synthetic test document.
 *
 * No Keep code and no framework: required from PHP, this file returns a
 * function that takes tax.json's "documents" list and returns each
 * document's bytes by its id. expectations.php records their sizes and
 * SHA-256s in expected.json; the tests that store them in the vault use the
 * same function, so the bytes they encrypt are the bytes expected.json names.
 */

return static function (array $documents): array {
    $escape = static fn (string $text): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);

    $made = [];

    foreach ($documents as $d) {
        $lines = [
            'SYNTHETIC TEST DOCUMENT - NOT A REAL RECORD',
            'Anvil Keep test fixture, tax year '.$d['tax_year'],
            $d['kind'].': '.$d['title'],
            'From: '.$d['from'],
            'Received: '.$d['received_on'],
            'Document '.$d['id'].'. Every name and figure here is made up.',
        ];

        $stream = "BT\n/F1 11 Tf\n72 720 Td\n14 TL\n";
        foreach ($lines as $i => $line) {
            $stream .= ($i === 0 ? '' : "T*\n").'('.$escape($line).") Tj\n";
        }
        $stream .= "ET\n";

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R /Lang (en-US) >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream',
            '<< /Title ('.$escape($d['title']).') /Producer (Anvil Keep test fixture) >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($n + 1)." 0 obj\n".$body."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n".'0000000000 65535 f '."\n";
        foreach ($offsets as $o) {
            $pdf .= sprintf('%010d 00000 n ', $o)."\n";
        }
        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R /Info 6 0 R >>'."\n".'startxref'."\n".$xref."\n".'%%EOF'."\n";

        $made[$d['id']] = $pdf;
    }

    return $made;
};

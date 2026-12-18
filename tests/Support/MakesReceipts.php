<?php

namespace Tests\Support;

use App\Attachments\AttachmentService;
use App\Models\Attachment;
use App\Models\StoredFile;
use App\Models\Transaction;
use App\Vault\Vault;
use GdImage;
use RuntimeException;

/**
 * The fixture's three attachments (KEEP_0.4_PLAN.md, "Fixture additions": a
 * small PNG, a JPEG with GPS data, to prove it is dropped, and a PDF), and the
 * other files the attachment tests need, made by the test itself from
 * nothing: drawn with gd, or written byte by byte. None is a real document.
 */
trait MakesReceipts
{
    /** A small PNG: a receipt-like strip with a hidden text chunk (a comment) that must not be kept. */
    protected function receiptPng(int $width = 40, int $height = 60): string
    {
        $image = $this->drawReceipt($width, $height);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        // A tEXt chunk after the header: "Comment", "made-up hidden note".
        $text = "Comment\x00made-up hidden note";
        $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));

        return substr($png, 0, 33).$chunk.substr($png, 33);
    }

    /**
     * A JPEG as a phone would make it: the picture, then an EXIF block with a
     * rotation flag and a GPS position (made up: 37.5 N, 122.25 W), and a comment.
     */
    protected function receiptJpegWithGps(int $orientation = 1, int $width = 64, int $height = 32): string
    {
        $image = $this->drawReceipt($width, $height);
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();

        $exif = "Exif\x00\x00".$this->tiffWithGps($orientation);
        $app1 = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $comment = 'made-up camera comment';
        $com = "\xFF\xFE".pack('n', strlen($comment) + 2).$comment;

        // After SOI, before gd's own segments.
        return substr($jpeg, 0, 2).$app1.$com.substr($jpeg, 2);
    }

    protected function receiptWebp(int $width = 30, int $height = 20): string
    {
        $image = $this->drawReceipt($width, $height);
        ob_start();
        imagewebp($image, null, 80);

        return (string) ob_get_clean();
    }

    /** A one-page PDF, written by hand: a warranty card with one line of text. */
    protected function receiptPdf(string $line = 'Made-up warranty card'): string
    {
        $stream = 'BT /F1 12 Tf 72 720 Td ('.$line.') Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    /** The start of a ZIP archive (an empty one), to be named as something else. */
    protected function zipBytes(): string
    {
        return "PK\x05\x06".str_repeat("\x00", 18);
    }

    /**
     * The fixture's three receipts attached to Costco on October 18 (the split
     * one), through Keep's own service, as a person would.
     *
     * @return array{transaction: Transaction, png: Attachment, jpeg: Attachment, pdf: Attachment, given: array{png: string, jpeg: string, pdf: string}}
     */
    protected function attachTheThreeReceipts(?Transaction $transaction = null): array
    {
        $transaction ??= Transaction::query()->where('payee', 'Costco')->where('date', '2026-10-18')->firstOrFail();
        $service = app(AttachmentService::class);
        $given = ['png' => $this->receiptPng(), 'jpeg' => $this->receiptJpegWithGps(), 'pdf' => $this->receiptPdf()];

        return [
            'transaction' => $transaction,
            'jpeg' => $service->add($transaction, 'costco-receipt.jpg', $given['jpeg']),
            'png' => $service->add($transaction, 'costco-receipt-back.png', $given['png']),
            'pdf' => $service->add($transaction, 'kettle-warranty.pdf', $given['pdf']),
            'given' => $given,
        ];
    }

    /**
     * The path of a stored attachment's file in the test's data folder, by
     * the plain file's SHA-256: from Keep 0.6 the encrypted file in the
     * vault; a file from before 0.6 (no stored file yet) in the attachments store.
     */
    protected function storedPath(string $hash): string
    {
        $encrypted = StoredFile::query()->where('plain_sha256', $hash)->value('encrypted_sha256');

        return $encrypted === null ? AttachmentService::store()->path($hash) : Vault::store()->path((string) $encrypted);
    }

    /** A stored attachment's plain bytes, decrypted from the vault and checked against its SHA-256. */
    protected function storedBytes(string $hash): string
    {
        $file = StoredFile::query()->where('plain_sha256', $hash)->firstOrFail();

        return app(Vault::class)->bytes($file);
    }

    /**
     * The plain SHA-256 of every file kept: those in the vault whose
     * encrypted file is there, and those still in the clear in the attachments store.
     *
     * @return list<string>
     */
    protected function storedHashes(): array
    {
        $vault = Vault::store();
        $hashes = StoredFile::query()->get()->filter(fn (StoredFile $f): bool => $vault->has($f->encrypted_sha256))->pluck('plain_sha256')->all();

        return array_values(array_unique(array_merge($hashes, AttachmentService::store()->hashes())));
    }

    protected function isStored(string $hash): bool
    {
        return in_array($hash, $this->storedHashes(), true);
    }

    private function drawReceipt(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);

        if (! $image instanceof GdImage) {
            throw new RuntimeException('gd could not make a picture.');
        }

        imagefill($image, 0, 0, (int) imagecolorallocate($image, 250, 248, 240));

        for ($y = 4; $y < $height - 2; $y += 6) {
            imagefilledrectangle($image, 3, $y, max(4, $width - 4 - ($y % 13)), $y + 1, (int) imagecolorallocate($image, 40, 40, 60));
        }

        // A mark in the top left corner, to tell which way up the picture is.
        imagefilledrectangle($image, 0, 0, 2, 2, (int) imagecolorallocate($image, 200, 0, 0));

        return $image;
    }

    /** A little-endian TIFF block: IFD0 with Orientation and a GPS pointer, then the GPS directory. */
    private function tiffWithGps(int $orientation): string
    {
        $entry = static fn (int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count).str_pad($value, 4, "\x00");

        // IFD0 at 8: two entries (2 + 24 + 4 = 30 bytes), so the GPS IFD starts at 38.
        $ifd0 = pack('v', 2)
            .$entry(0x0112, 3, 1, pack('v', $orientation))
            .$entry(0x8825, 4, 1, pack('V', 38))
            .pack('V', 0);

        // GPS IFD at 38: four entries (2 + 48 + 4 = 54 bytes), its rationals from 92.
        $latitude = pack('VVVVVV', 37, 1, 30, 1, 0, 1);
        $longitude = pack('VVVVVV', 122, 1, 15, 1, 0, 1);
        $gps = pack('v', 4)
            .$entry(0x0001, 2, 2, "N\x00")
            .$entry(0x0002, 5, 3, pack('V', 92))
            .$entry(0x0003, 2, 2, "W\x00")
            .$entry(0x0004, 5, 3, pack('V', 92 + 24))
            .pack('V', 0);

        return "II*\x00".pack('V', 8).$ifd0.$gps.$latitude.$longitude;
    }
}

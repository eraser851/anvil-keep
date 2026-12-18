<?php

namespace App\Support;

use DateTimeInterface;
use LogicException;

/**
 * A ZIP archive written as it goes, to a sink (Keep 0.6: the package and
 * "Download all documents"), so a decrypted document is never written to
 * disk and never whole in memory twice. Entries are stored, not compressed
 * (PDFs and pictures are compressed already), each followed by a data
 * descriptor with its CRC-32 and sizes, the names in UTF-8. Every entry is
 * under 4 GB and there are fewer than 65,535, so the plain ZIP format is
 * enough; a larger archive is refused rather than written wrongly.
 */
final class ZipStream
{
    private const MAX = 0xFFFFFFFF;

    /** @var callable(string): void */
    private $sink;

    private int $offset = 0;

    /** @var list<array{name: string, crc: int, size: int, offset: int}> */
    private array $entries = [];

    private bool $finished = false;

    private int $dosTime;

    private int $dosDate;

    /** @param  callable(string): void  $sink */
    public function __construct(callable $sink, DateTimeInterface $at)
    {
        $this->sink = $sink;
        $this->dosTime = ((int) $at->format('G') << 11) | ((int) $at->format('i') << 5) | intdiv((int) $at->format('s'), 2);
        $this->dosDate = (max(0, (int) $at->format('Y') - 1980) << 9) | ((int) $at->format('n') << 5) | (int) $at->format('j');
    }

    public function addString(string $name, string $bytes): void
    {
        $this->add($name, static function (callable $write) use ($bytes): void {
            $write($bytes);
        });
    }

    /**
     * An entry whose bytes $producer hands to the writer it is given, in as
     * many pieces as it likes.
     *
     * @param  callable(callable(string): void): void  $producer
     */
    public function add(string $name, callable $producer): void
    {
        if ($this->finished) {
            throw new LogicException('The archive is finished.');
        }

        $name = str_replace('\\', '/', $name);
        $offset = $this->offset;
        $this->write(pack('VvvvvvVVVvv', 0x04034B50, 20, 0x0808, 0, $this->dosTime, $this->dosDate, 0, 0, 0, strlen($name), 0).$name);

        $crc = hash_init('crc32b');
        $size = 0;
        $producer(function (string $chunk) use ($crc, &$size): void {
            hash_update($crc, $chunk);
            $size += strlen($chunk);
            $this->write($chunk);
        });

        if ($size > self::MAX) {
            throw new LogicException('An entry is too large for a plain ZIP archive.');
        }

        $crc32 = (int) hexdec(hash_final($crc));
        $this->write(pack('VVVV', 0x08074B50, $crc32, $size, $size));
        $this->entries[] = ['name' => $name, 'crc' => $crc32, 'size' => $size, 'offset' => $offset];
    }

    public function finish(): void
    {
        $start = $this->offset;
        $directory = '';

        foreach ($this->entries as $e) {
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 0x031E, 20, 0x0808, 0, $this->dosTime, $this->dosDate, $e['crc'], $e['size'], $e['size'], strlen($e['name']), 0, 0, 0, 0, 0o100644 << 16, $e['offset']).$e['name'];
        }

        if ($start > self::MAX || count($this->entries) > 0xFFFF) {
            throw new LogicException('The archive is too large for a plain ZIP archive.');
        }

        $this->write($directory);
        $this->write(pack('VvvvvVVv', 0x06054B50, 0, 0, count($this->entries), count($this->entries), strlen($directory), $start, 0));
        $this->finished = true;
    }

    private function write(string $bytes): void
    {
        $this->offset += strlen($bytes);
        ($this->sink)($bytes);
    }
}

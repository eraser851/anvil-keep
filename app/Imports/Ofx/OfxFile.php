<?php

namespace App\Imports\Ofx;

/**
 * What an OFX or QFX file holds: its version, the institution, and one
 * statement per account.
 */
final class OfxFile
{
    /**
     * @param  string|null  $version  the version in the header, such as "102" or "220"
     * @param  bool  $isQfx  whether it carries Quicken's Intuit tags (INTU.BID and others)
     * @param  list<OfxStatement>  $statements
     * @param  list<string>  $notes  quirks Keep handled, in plain words
     */
    public function __construct(
        public readonly ?string $version,
        public readonly bool $isQfx,
        public readonly ?string $institutionName,
        public readonly ?string $institutionId,
        public readonly array $statements,
        public readonly string $encoding,
        public readonly array $notes = [],
    ) {}

    /** "OFX 1.02" or "OFX 2.2.0", for the file line. */
    public function versionLabel(): string
    {
        $version = (string) $this->version;

        if (preg_match('/^(\d)(\d)(\d)$/', $version, $m) === 1) {
            return $m[1] === '1' ? "OFX {$m[1]}.{$m[2]}{$m[3]}" : "OFX {$m[1]}.{$m[2]}.{$m[3]}";
        }

        return $version === '' ? 'OFX' : "OFX {$version}";
    }
}

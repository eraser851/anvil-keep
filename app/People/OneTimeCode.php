<?php

namespace App\People;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A one-time code (Keep 0.7, H4): twelve characters in three groups of four,
 * 60 random bits, that stands in for a new person's password until they choose
 * their own. It exists in the clear only here, to be shown once; the database
 * holds its hash.
 *
 * The letters I, L, O and U are never used, so 1 and 0 are always digits. When
 * a code is typed, spaces, hyphens and small letters make no difference, and
 * those look-alikes are read as the digits.
 */
final readonly class OneTimeCode
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const GROUPS = 3;

    private const GROUP_LENGTH = 4;

    private function __construct(#[SensitiveParameter] private string $characters, public CarbonImmutable $expiresAt) {}

    public static function make(CarbonImmutable $expiresAt): self
    {
        $characters = '';

        for ($i = 0; $i < self::GROUPS * self::GROUP_LENGTH; $i++) {
            $characters .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return new self($characters, $expiresAt);
    }

    /** What was typed, as a code is hashed. */
    public static function read(#[SensitiveParameter] string $typed): string
    {
        return strtr((string) preg_replace('/[\s\-]+/u', '', strtoupper($typed)), ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    /** As it is hashed and checked: no spaces or hyphens. */
    public function plain(): string
    {
        return $this->characters;
    }

    /** @return list<string> the three groups, for the page that shows it once */
    public function groups(): array
    {
        return str_split($this->characters, self::GROUP_LENGTH);
    }

    /** Never printed by a dump or a log. */
    public function __debugInfo(): array
    {
        return ['expiresAt' => $this->expiresAt];
    }
}

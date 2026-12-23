<?php

namespace App\Vault;

use LogicException;
use SensitiveParameter;

/**
 * The recovery key (Keep 0.7, H11): 160 random bits, written as eight groups
 * of four letters and digits. The alphabet has no I, L, O or U, so 1 and 0 are
 * always digits. It is shown once and never stored; the database holds only
 * the vault key sealed under what it makes.
 */
final class RecoveryKey
{
    public const GROUPS = 8;

    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private function __construct(#[SensitiveParameter] private string $random) {}

    public static function make(): self
    {
        return new self(random_bytes(VaultCrypto::RECOVERY_BYTES));
    }

    /** What was typed, with or without hyphens and spaces, in either case; null when it can't be a recovery key. */
    public static function read(#[SensitiveParameter] string $typed): ?self
    {
        $text = self::plain($typed);

        if (strlen($text) !== self::GROUPS * 4 || strspn($text, self::ALPHABET) !== strlen($text)) {
            return null;
        }

        $random = '';

        // Eight characters of five bits are five bytes.
        foreach (str_split($text, 8) as $part) {
            $bits = 0;

            foreach (str_split($part) as $character) {
                $bits = ($bits << 5) | (int) strpos(self::ALPHABET, $character);
            }

            $random .= substr(pack('J', $bits), 3);
        }

        return new self($random);
    }

    /** @internal for the half the server keeps while the key is on screen (PassphraseSetup) */
    public static function fromRandom(#[SensitiveParameter] string $random): self
    {
        return strlen($random) === VaultCrypto::RECOVERY_BYTES ? new self($random) : throw new LogicException('Not a recovery key.');
    }

    /** @internal */
    public function random(): string
    {
        return $this->random;
    }

    /** @return list<string> eight groups of four, group 1 first */
    public function groups(): array
    {
        $text = '';

        foreach (str_split($this->random, 5) as $part) {
            $bits = unpack('J', "\0\0\0".$part)[1];

            for ($shift = 35; $shift >= 0; $shift -= 5) {
                $text .= self::ALPHABET[($bits >> $shift) & 31];
            }
        }

        return str_split($text, 4);
    }

    /** In one line: TFHM-P1YX-… */
    public function text(): string
    {
        return implode('-', $this->groups());
    }

    /** Whether this is what group $number (1 to 8) says. */
    public function groupIs(int $number, #[SensitiveParameter] string $typed): bool
    {
        return hash_equals($this->groups()[$number - 1], self::plain($typed));
    }

    /** The 32-byte key it makes. */
    public function key(): string
    {
        return VaultCrypto::recoveryKey($this->random);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['recovery key' => '(not shown)'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('A recovery key is never serialized.');
    }

    public function __destruct()
    {
        sodium_memzero($this->random);
    }

    private static function plain(#[SensitiveParameter] string $typed): string
    {
        return strtoupper((string) preg_replace('/[\s\-]+/', '', $typed));
    }
}

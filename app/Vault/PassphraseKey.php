<?php

namespace App\Vault;

use Anvil\Platform\Backup\KdfParams;
use LogicException;
use SensitiveParameter;

/**
 * The key a passphrase made, with the salt and the cost it was made with
 * (Keep 0.7, H10), which are stored beside what it seals.
 */
final class PassphraseKey
{
    public function __construct(
        #[SensitiveParameter] private string $key,
        public readonly string $salt,
        public readonly KdfParams $cost,
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    /** vault_keys.kdf */
    public function kdf(): string
    {
        return json_encode(['algorithm' => 'argon2id13', 'opslimit' => $this->cost->opslimit, 'memlimit' => $this->cost->memlimit], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['passphrase key' => '(not shown)'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('A passphrase\'s key is never serialized.');
    }

    public function __destruct()
    {
        sodium_memzero($this->key);
    }
}

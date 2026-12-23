<?php

namespace App\Vault;

use Carbon\CarbonImmutable;

/** What Settings › Documents passphrase says about it (Keep 0.7; mockups vault-off and vault-on). */
final class PassphraseStatus
{
    public function __construct(
        public readonly bool $on,
        public readonly ?CarbonImmutable $since,
        public readonly ?CarbonImmutable $recoveryMadeAt,
        /** Tax documents with a file, the removed ones not counted. */
        public readonly int $documents,
        /** Attachments kept in the vault. */
        public readonly int $attachments,
        /** Files added while the vault was locked, to be settled at the next unlock. */
        public readonly int $waiting,
        /** Files from before 0.6 still in the clear in the data folder: no passphrase protects them until they are encrypted. */
        public readonly int $inTheClear,
        /** One of App\Vault\OldWraps's answers about the wraps before the present ones, or null with the passphrase off. */
        public readonly ?string $oldWraps,
    ) {}
}

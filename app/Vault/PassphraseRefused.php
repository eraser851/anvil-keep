<?php

namespace App\Vault;

use App\Support\KeepException;

/**
 * What is wrong with what was typed on a passphrase form, by field, so that
 * each message goes beside its own box (Keep 0.7, H15; mockup vault-setup-short).
 * It never quotes what was typed.
 */
final class PassphraseRefused extends KeepException
{
    /** @param  non-empty-array<string, string>  $errors  field => message */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}

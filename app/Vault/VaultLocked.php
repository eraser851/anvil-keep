<?php

namespace App\Vault;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A vault file was asked for while the documents passphrase is on and this
 * session has not unlocked the vault (Keep 0.7, section C). Every reader goes
 * through App\Vault\Vault, which throws it; nothing is sent, and nothing about
 * the file is said.
 *
 * It is not a VaultException ("this file can't be opened"): the file is well,
 * and opens after unlocking. 423 is HTTP's "Locked", as the app lock answers a
 * script; 403 stays what a person's role may never do.
 */
final class VaultLocked extends HttpException
{
    public const SAYS = 'The vault is locked. Unlock it with the documents passphrase, then open this again.';

    public function __construct()
    {
        parent::__construct(423, self::SAYS);
    }
}

<?php

namespace App\Vault;

use RuntimeException;

/**
 * A stored file that can't be opened or stored, for any reason: the key that
 * opens it isn't this install's, a byte of it was changed, it is missing or cut
 * short, or it doesn't decrypt to the SHA-256 it was stored with. The message
 * is for the log (it never quotes a key or a file's content); what the person
 * reads is CANT_OPEN, the same whatever the cause, as the mockup has it.
 */
class VaultException extends RuntimeException
{
    /** What the pages say about a stored file that can't be opened (mockup document-cant-open). */
    public const CANT_OPEN = 'This file can\'t be opened with this install\'s key. It may have come from another install. Restore the backup it came with, or remove it.';
}

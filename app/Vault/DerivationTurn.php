<?php

namespace App\Vault;

use Anvil\Platform\Backup\KdfParams;
use Anvil\Platform\DataDirectory;
use App\Support\KeepException;
use Closure;
use SensitiveParameter;
use SodiumException;

/**
 * Turning a passphrase into a key, one at a time on an install (Keep 0.7,
 * H12): each takes 256 MiB that PHP's memory limit does not count, so a small
 * home server must never be made to run several at once. A second request waits
 * a few seconds for its turn, and is then told to try again.
 *
 * (A backup sealed with a passphrase of its own runs the same function in the
 * shared platform, outside this turn, once per backup.)
 */
class DerivationTurn
{
    /** The platform's profile (3 passes, 256 MiB), recorded with each key it makes. */
    public const PROFILE = 'moderate';

    /** In the data folder, and not in its tmp, where old files are swept. */
    public const LOCK_FILE = 'vault-passphrase.lock';

    /** How long a request waits for its turn. */
    public const WAIT_SECONDS = 10;

    /**
     * Run $work when no one else's turn is on. What is decided from a
     * derivation (was it wrong, how long to wait) belongs inside too, so that
     * tries sent together are counted one after another.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws UnlockRefused it was not this request's turn in time
     */
    public function run(Closure $work): mixed
    {
        return FileLock::run(DataDirectory::path(self::LOCK_FILE), static::WAIT_SECONDS, $work, static fn () => throw UnlockRefused::busy());
    }

    /** The key a new passphrase makes, with a new salt. Takes a turn of its own. */
    public function forNew(#[SensitiveParameter] string $passphrase): PassphraseKey
    {
        return $this->run(fn (): PassphraseKey => $this->derive($passphrase, random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES), KdfParams::profile(self::PROFILE)));
    }

    /**
     * The key itself. Call it only inside run().
     *
     * @throws KeepException
     */
    public function derive(#[SensitiveParameter] string $passphrase, string $salt, KdfParams $cost): PassphraseKey
    {
        try {
            return new PassphraseKey(VaultCrypto::passphraseKey($passphrase, $salt, $cost->opslimit, $cost->memlimit), $salt, $cost);
        } catch (SodiumException) {
            throw new KeepException(sprintf('This computer couldn\'t give Keep the %d MB of memory a passphrase needs, so nothing was done. Close something else on it, then try again.', intdiv($cost->memlimit, 1048576)));
        }
    }
}

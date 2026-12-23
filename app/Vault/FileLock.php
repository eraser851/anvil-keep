<?php

namespace App\Vault;

use Closure;

/**
 * One process at a time, by the operating system's own lock on a file, as the
 * shared platform's backups and scheduler do it. It needs no database and no
 * cache, so it is the same on every engine and cache store. It has no
 * time limit that could run out under a slow computer, and the system lets go
 * of it when a process ends, however it ends.
 */
final class FileLock
{
    /** Between two looks at a lock someone else holds. */
    private const LOOK_AGAIN_MS = 50;

    /**
     * Run $work while holding the lock, waiting at most $seconds for it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  Closure(): never  $busy  called, and expected to throw, when the lock could not be had in time
     * @return T
     *
     * @throws VaultException the file can't be made
     */
    public static function run(string $path, float $seconds, Closure $work, Closure $busy): mixed
    {
        $folder = dirname($path);

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new VaultException('A lock file could not be made in the data folder. Check that this site may write to it.');
        }

        $handle = @fopen($path, 'c');

        if ($handle === false) {
            throw new VaultException('A lock file could not be made in the data folder. Check that this site may write to it.');
        }

        try {
            @chmod($path, 0600);
            $until = hrtime(true) + (int) ($seconds * 1_000_000_000);

            while (! @flock($handle, LOCK_EX | LOCK_NB)) {
                if (hrtime(true) >= $until) {
                    $busy();
                }

                usleep(self::LOOK_AGAIN_MS * 1000);
            }

            try {
                return $work();
            } finally {
                @flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}

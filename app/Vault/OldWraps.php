<?php

namespace App\Vault;

use Anvil\Core\Clock;
use App\Models\VaultKey;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The bytes of a wrap that was replaced (Keep 0.7, plan section C). A row that
 * changes leaves its old bytes in the database file's free space and in its
 * write-ahead log, where whoever has the data folder could find the wrap that
 * app.key opens, or one under the passphrase or recovery key that was changed.
 *
 *  - SQLite: the log is emptied into the file, the whole file is written anew
 *    without its free space (VACUUM), and the log is emptied again and cut to
 *    nothing. What the disk itself keeps of a file's former blocks is not in
 *    anyone's hands here.
 *  - MySQL and MariaDB: nothing is done and nothing promised. Their pages,
 *    undo and binary logs are the server's.
 */
final class OldWraps
{
    /** Gone from the SQLite file and its log. */
    public const ERASED = 'erased';

    /** Still there: the database was in use. The next unlock tries again. */
    public const LEFT = 'left';

    /** MySQL or MariaDB. */
    public const NOT_PROMISED = 'not_promised';

    private const TRIES = 2;

    /** What is known now, changing nothing. */
    public function state(): string
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return self::NOT_PROMISED;
        }

        return VaultKey::query()->where('wrapping', VaultCrypto::PASSPHRASE_WRAPPING)->whereNull('old_wraps_erased_at')->exists() ? self::LEFT : self::ERASED;
    }

    public function erase(): string
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite') {
            return self::NOT_PROMISED;
        }

        if (! self::isInMemory($connection) && ! $this->rewrite($connection)) {
            Log::warning('The database file could not be written anew, so the old wrap of the vault\'s key may still be in it. The next unlock tries again.', ['event' => 'vault.old_wraps_left']);

            return self::LEFT;
        }

        VaultKey::query()->where('wrapping', VaultCrypto::PASSPHRASE_WRAPPING)->update(['old_wraps_erased_at' => Clock::utc()]);

        return self::ERASED;
    }

    private function rewrite(Connection $connection): bool
    {
        // VACUUM can't run inside a change, and a change could still be undone.
        if ($connection->transactionLevel() > 0) {
            return false;
        }

        $secureDelete = (int) $connection->scalar('PRAGMA secure_delete');
        $tempStore = (int) $connection->scalar('PRAGMA temp_store');

        try {
            $connection->statement('PRAGMA secure_delete = ON');
            // The copy VACUUM makes on the way stays in memory, not in the system's folder for temporary files.
            $connection->statement('PRAGMA temp_store = MEMORY');

            for ($try = 0; $try < self::TRIES; $try++) {
                if (self::emptyTheLog($connection) && $connection->statement('VACUUM') && self::emptyTheLog($connection)) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            Log::warning('The database file could not be written anew.', ['event' => 'vault.vacuum_failed', 'error' => $e::class]);
        } finally {
            $connection->statement('PRAGMA temp_store = '.$tempStore);
            $connection->statement('PRAGMA secure_delete = '.$secureDelete);
        }

        return false;
    }

    /** False while someone still reads from the log. */
    private static function emptyTheLog(Connection $connection): bool
    {
        return (int) ($connection->select('PRAGMA wal_checkpoint(TRUNCATE)')[0]->busy ?? 1) === 0;
    }

    private static function isInMemory(Connection $connection): bool
    {
        $name = $connection->getDatabaseName();

        return $name === '' || $name === ':memory:' || str_contains($name, 'mode=memory');
    }
}

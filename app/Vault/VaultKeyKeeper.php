<?php

namespace App\Vault;

use Anvil\Core\Clock;
use Anvil\Platform\AppKey;
use Anvil\Platform\Backup\SealedSecretKeeper;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\FileChanges;
use Anvil\Platform\Transfer\TransferException;
use App\History\Action;
use App\Models\VaultKey;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/**
 * The vault key in backups (Keep 0.6, plan section B and Z9 as corrected
 * December 16; the shared platform's "secrets" entry, Anvil Books 58341da),
 * registered in config/anvil.php under backup_secrets as "vault_key".
 *
 * A backup does not carry the application key, and the vault key in the
 * database is sealed under a key derived from it, so a backup restored into a
 * new install could open no document. So every backup also carries the vault
 * keys themselves, unsealed, inside the backup's own encryption (and only
 * there: an export never carries them). A restore seals each again under the
 * new install's key.
 *
 * With the documents passphrase on (Keep 0.7, H14) a backup carries no vault
 * key at all, whoever makes it and whether their session is unlocked or not:
 * the key travels in its row, sealed under the passphrase and the recovery
 * key, and a restore leaves that row as it came. So scheduled backups need no
 * unlock, and a backup's documents open only with what opened them before.
 *
 * The secret: "KVK1", then for each vault key that opens here, its id (8
 * bytes, big-endian) and its 32 bytes.
 */
final class VaultKeyKeeper implements SealedSecretKeeper
{
    private const MAGIC = 'KVK1';

    private const ENTRY = 40;

    public function __construct(private readonly VaultKeys $keys) {}

    public function secretForBackup(): ?string
    {
        if (VaultKey::query()->where('wrapping', VaultCrypto::PASSPHRASE_WRAPPING)->exists()) {
            return null;
        }

        $secret = '';

        foreach (VaultKey::query()->orderBy('id')->pluck('id') as $id) {
            $key = $this->keys->open((int) $id);

            // A key that doesn't open here can't be carried; its files can't be opened here either.
            if ($key !== null) {
                $secret .= pack('J', (int) $id).$key;
            }
        }

        return $secret === '' ? null : self::MAGIC.$secret;
    }

    /**
     * Seal each vault key the backup carries again under this install's key,
     * in the restored rows. A key the backup did not carry (a backup made
     * before there was one, or by an install that couldn't open it) is left
     * as it came: if it opens with this install's key (the same install), it
     * works; otherwise its documents show "can't be opened", and the history
     * says why. A key sealed under a passphrase stays as it came too, and
     * nothing is missing: it opens as it did in the install that made the backup.
     *
     * @throws TransferException
     */
    public function restoreSecret(#[\SensitiveParameter] ?string $secret, Connection $database, FileChanges $files): void
    {
        $carried = $secret === null ? [] : self::decode($secret);
        $rows = $database->table('vault_keys')->orderBy('id')->get(['id', 'wrapped_key', 'wrapping']);

        if ($rows->isEmpty()) {
            return;
        }

        $installKey = $this->installKey($files);
        $now = Clock::utc();
        $locked = [];

        foreach ($rows as $row) {
            if ($row->wrapping === VaultCrypto::PASSPHRASE_WRAPPING) {
                continue;
            }

            $id = (int) $row->id;
            $key = $carried[$id] ?? null;

            if ($key === null) {
                if ($row->wrapping !== VaultCrypto::WRAPPING || VaultCrypto::openVaultKey((string) $row->wrapped_key, $installKey) === null) {
                    $locked[] = $id;
                }

                continue;
            }

            if (! $this->belongs($database, $id, $key)) {
                throw new TransferException('The vault key in this backup does not open the documents stored with it, so the backup is damaged. Nothing was restored.');
            }

            // Restored into the install that made it (the same application key): its row opens as it is, and stays as it is.
            $opened = $row->wrapping === VaultCrypto::WRAPPING ? VaultCrypto::openVaultKey((string) $row->wrapped_key, $installKey) : null;

            if ($opened !== null && hash_equals($opened, $key)) {
                sodium_memzero($opened);

                continue;
            }

            $database->table('vault_keys')->where('id', $id)->update([
                'wrapped_key' => VaultCrypto::sealVaultKey($key, $installKey),
                'wrapping' => VaultCrypto::WRAPPING,
                'parameters' => json_encode(VaultCrypto::PARAMETERS, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'rewrapped_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($carried as $id => $key) {
            sodium_memzero($carried[$id]);
        }

        if ($locked !== []) {
            $files = (int) $database->table('stored_files')->whereIn('vault_key_id', $locked)->count();
            Log::warning('A restore brought vault keys that this install cannot open.', ['event' => 'vault.restored_without_key', 'keys' => count($locked), 'files' => $files]);
            $database->table('activity_history')->insert([
                'happened_at' => $now->format('Y-m-d H:i:s'),
                'user_id' => null,
                'action' => Action::VAULT_RESTORED_WITHOUT_KEY,
                'subject_type' => 'vault',
                'subject_id' => null,
                'old_values' => null,
                'new_values' => json_encode(['files' => $files, 'keys' => count($locked)], JSON_THROW_ON_ERROR),
            ]);
        }

        $this->keys->forget();
    }

    /**
     * The secret's keys by id.
     *
     * @return array<int, string>
     *
     * @throws TransferException
     */
    public static function decode(#[\SensitiveParameter] string $secret): array
    {
        $body = substr($secret, strlen(self::MAGIC));

        if (! str_starts_with($secret, self::MAGIC) || $body === '' || strlen($body) % self::ENTRY !== 0) {
            throw new TransferException('The vault key in this backup is damaged, so nothing was restored.');
        }

        $keys = [];

        foreach (str_split($body, self::ENTRY) as $entry) {
            $id = unpack('J', substr($entry, 0, 8))[1];

            if ($id < 1 || isset($keys[$id])) {
                throw new TransferException('The vault key in this backup is damaged, so nothing was restored.');
            }

            $keys[$id] = substr($entry, 8);
        }

        return $keys;
    }

    /** Whether the key opens the restored files' keys (one is enough; a key with no file is taken as it is). */
    private function belongs(Connection $database, int $id, #[\SensitiveParameter] string $key): bool
    {
        $file = $database->table('stored_files')->where('vault_key_id', $id)->orderBy('id')->first(['wrapped_file_key', 'encrypted_sha256', 'plain_sha256', 'sealed_while_locked']);

        if ($file === null) {
            return true;
        }

        $fileKey = $file->sealed_while_locked === null
            ? VaultCrypto::openFileKey((string) $file->wrapped_file_key, $key, (string) $file->encrypted_sha256, (string) $file->plain_sha256)
            : VaultCrypto::openFileKeySealedTo((string) $file->wrapped_file_key, $key, (string) $file->encrypted_sha256, (string) $file->plain_sha256);

        if ($fileKey === null) {
            return false;
        }

        sodium_memzero($fileKey);

        return true;
    }

    /**
     * This install's wrapping key. A command restoring into a new install
     * made from the plain files may run before any page has made app.key: it
     * is made now (and taken away again if the restore is undone).
     *
     * @throws TransferException
     */
    private function installKey(FileChanges $files): string
    {
        if ((string) config('app.key') === '') {
            $appKey = new AppKey;

            try {
                if (! $appKey->exists()) {
                    $files->remember($appKey->path());
                }

                $key = $appKey->readOrCreate();
            } catch (StorageException) {
                $key = null;
            }

            if ($key === null) {
                throw new TransferException('This install has no application key yet, and none could be made in its data folder, so the documents in this backup could not be kept openable. Nothing was restored.');
            }

            config(['app.key' => $key]);
        }

        try {
            return $this->keys->installKey();
        } catch (VaultException) {
            throw new TransferException('This install\'s application key cannot be read, so the documents in this backup could not be kept openable. Nothing was restored.');
        }
    }
}

<?php

namespace App\Vault;

use Anvil\Core\Clock;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use Anvil\Platform\StorageException;
use App\Models\StoredFile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * The vault's encrypted file store (Keep 0.6, plan section B as corrected
 * December 16, Z7), for 0.4's attachments and 0.6's tax documents alike.
 *
 *  - put(): the plain bytes are encrypted with a new file key (VaultCrypto)
 *    into a scratch file that only ever holds encrypted bytes, which goes into
 *    the data folder's "vault" store under the SHA-256 of those encrypted
 *    bytes (the shared FileStore, so exports, backups and restores carry and
 *    check it as they do any stored file). The stored file is then decrypted
 *    again and its SHA-256 compared with the plain file's before the row is
 *    written. One stored file per plain SHA-256: the same file stored twice
 *    gets one row, which both uses point at.
 *  - open(): the stored file must still match its name, its key must open,
 *    and it is decrypted once to check its SHA-256 against the plain file's
 *    before a single byte is handed out; then it is decrypted again, chunk by
 *    chunk, to the caller. Nothing decrypted is written to disk.
 *  - forgetUnused(): a stored file no attachment and no document uses goes,
 *    row and file, once the change that stopped using it is saved.
 *
 * Every failure to open is a VaultException; the pages say VaultException::
 * CANT_OPEN whatever the cause (fail closed: nothing is sent).
 *
 * With the documents passphrase on (Keep 0.7, plan section C), every read here
 * needs a session that has unlocked the vault, and throws VaultLocked without
 * one, whoever asks and for whatever: a document, an attachment, a package, a
 * year's download, "Check the files". Adding does not: while the vault is
 * locked the new file's key is sealed to the vault's public half, and
 * settle() wraps it as any other at the next unlock.
 */
final class Vault
{
    /** The store's name in config/anvil.php (transfer.file_stores). */
    public const STORE = 'vault';

    /** The largest plain file the vault takes: 10 MB, as attachments (plan section B). */
    public const MAX_PLAIN_BYTES = 10485760;

    /** The store's own limit: the largest plain file once encrypted (17 bytes more per 64 KiB chunk). */
    public const MAX_STORED_BYTES = self::MAX_PLAIN_BYTES + (self::MAX_PLAIN_BYTES / VaultCrypto::CHUNK + 1) * SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    /** An encrypted file in the store with no row is left alone this long (a put in progress), then swept. */
    private const ORPHAN_AFTER = 3600;

    public function __construct(private readonly VaultKeys $keys) {}

    public static function store(): FileStore
    {
        $store = FileStores::find(self::STORE);

        if ($store === null) {
            throw new LogicException('The vault store is not registered in config/anvil.php (transfer.file_stores).');
        }

        return $store;
    }

    /**
     * Encrypt and store a file's bytes, or find the stored file that has them
     * already. A stored file with the same plain bytes that can no longer be
     * opened (damaged, missing, or under a key this install doesn't have) is
     * stored again in its place, so every row that uses it opens again. While
     * the vault is locked a stored file can't be opened to see: it is taken as
     * good when its encrypted bytes still match their name.
     *
     * @throws VaultException
     */
    public function put(#[\SensitiveParameter] string $plain): StoredFile
    {
        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            throw new VaultException('A file could not be read.');
        }

        try {
            fwrite($stream, $plain);
            rewind($stream);

            return $this->putStream($stream, hash('sha256', $plain));
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $plain  read to its end
     * @param  string  $plainSha256  what the stream's bytes hash to (checked)
     * @param  bool  $again  store it again even when it is stored already
     *
     * @throws VaultException
     */
    public function putStream($plain, string $plainSha256, bool $again = false): StoredFile
    {
        $existing = StoredFile::query()->where('plain_sha256', $plainSha256)->first();

        if ($existing !== null && ! $again && $this->isKept($existing)) {
            return $existing;
        }

        [$vaultKey, $key] = $this->keys->forStoring();
        $fileKey = VaultCrypto::newKey();
        $scratch = $this->scratchFile();

        try {
            $out = @fopen($scratch, 'w+b');

            if ($out === false) {
                throw new VaultException('A scratch file could not be made in the data folder.');
            }

            try {
                $made = VaultCrypto::encrypt($plain, $out, $fileKey);

                if (! hash_equals($plainSha256, $made['plain_sha256'])) {
                    throw new VaultException('The file changed while it was being stored.');
                }

                if (! @fflush($out)) {
                    throw new VaultException('An encrypted file could not be written to the data folder.');
                }

                rewind($out);
                $store = self::store();

                try {
                    $created = null;
                    $encryptedSha256 = $store->putStream($out, null, $created, true);
                } catch (StorageException $e) {
                    throw new VaultException($e->getMessage());
                }
            } finally {
                fclose($out);
            }
        } finally {
            @unlink($scratch);
        }

        // Read back from the store and decrypted: only a file that gives the plain bytes again is kept.
        $this->checkFile($encryptedSha256, $fileKey, $made['header'], $plainSha256);

        $values = [
            'vault_key_id' => $vaultKey->id,
            'encrypted_sha256' => $encryptedSha256,
            'plain_sha256' => $plainSha256,
            'plain_bytes' => $made['plain_bytes'],
            'encrypted_bytes' => $made['encrypted_bytes'],
            'wrapped_file_key' => $key === null
                ? VaultCrypto::sealFileKeyTo((string) $vaultKey->public_key, $fileKey, $encryptedSha256, $plainSha256)
                : VaultCrypto::sealFileKey($fileKey, $key, $encryptedSha256, $plainSha256),
            'sealed_while_locked' => $key === null ? Clock::utc() : null,
            'stream_header' => base64_encode($made['header']),
            'cipher' => VaultCrypto::CIPHER,
            'chunk_bytes' => VaultCrypto::CHUNK,
            'encrypted_at' => Clock::utc(),
        ];
        sodium_memzero($fileKey);

        try {
            if ($existing !== null) {
                $old = $existing->encrypted_sha256;
                $existing->forceFill($values)->save();

                if ($old !== $encryptedSha256) {
                    DB::afterCommit(static function () use ($old): void {
                        if (! StoredFile::query()->where('encrypted_sha256', $old)->exists()) {
                            self::store()->delete($old);
                        }
                    });
                }

                return $existing;
            }

            return StoredFile::query()->create($values);
        } catch (Throwable $e) {
            // The same file stored by someone else at the same moment: theirs is used, as if it had been there.
            $theirs = $e instanceof UniqueConstraintViolationException ? StoredFile::query()->where('plain_sha256', $plainSha256)->first() : null;

            // The row was not kept: neither is the file, unless another row uses it.
            if (! StoredFile::query()->where('encrypted_sha256', $encryptedSha256)->exists()) {
                self::store()->delete($encryptedSha256);
            }

            if ($theirs !== null && $this->isKept($theirs)) {
                return $theirs;
            }

            throw $e;
        }
    }

    /** Whether a stored file is behind the passphrase and this session has not unlocked it. Says nothing about the file itself. */
    public function isLocked(StoredFile $file): bool
    {
        return $this->keys->waitsForUnlock($file->vault_key_id);
    }

    /**
     * For what reads every stored file: refused as a whole while the vault is locked.
     *
     * @throws VaultLocked
     */
    public function requireUnlocked(): void
    {
        if (! $this->keys->areUnlocked() && $this->keys->passphraseMark() !== null) {
            throw new VaultLocked;
        }
    }

    /**
     * Wrap the keys of the files added while the vault was locked as every
     * other file's is, now that it is unlocked (Keep 0.7, H13). One that does
     * not open, or was sealed for another file, stays as it is and can't be
     * opened: it was not Keep that sealed it, or someone changed it.
     *
     * @return array{settled: int, failed: int}
     */
    public function settle(): array
    {
        $result = ['settled' => 0, 'failed' => 0];
        $this->putThePublicHalfRight();

        foreach (StoredFile::query()->whereNotNull('sealed_while_locked')->orderBy('id')->get() as $file) {
            $vaultKey = $this->keys->open($file->vault_key_id);

            if ($vaultKey === null) {
                continue;
            }

            $fileKey = VaultCrypto::openFileKeySealedTo($file->wrapped_file_key, $vaultKey, $file->encrypted_sha256, $file->plain_sha256);

            if ($fileKey === null) {
                $result['failed']++;
                Log::warning('The key of a file added while the vault was locked does not open.', ['event' => 'vault.not_settled', 'stored_file' => $file->id]);

                continue;
            }

            // Only if it is still the row that was read: the file may have been added again, or removed, meanwhile.
            $result['settled'] += StoredFile::query()->whereKey($file->id)->where('wrapped_file_key', $file->wrapped_file_key)->update([
                'wrapped_file_key' => VaultCrypto::sealFileKey($fileKey, $vaultKey, $file->encrypted_sha256, $file->plain_sha256),
                'sealed_while_locked' => null,
            ]);
            sodium_memzero($fileKey);
        }

        return $result;
    }

    /**
     * Someone who can write to the database could have put a public half of
     * their own there, to read what is added while the vault is locked. The
     * vault key makes the true one, so an unlock sees it and puts it right.
     */
    private function putThePublicHalfRight(): void
    {
        foreach ($this->keys->behindThePassphrase() as $row) {
            $vaultKey = $this->keys->open($row);

            if ($vaultKey !== null && ! hash_equals($public = VaultCrypto::publicKey($vaultKey), (string) $row->public_key)) {
                Log::error('The vault\'s public key was not the vault key\'s own, and was put right. Files added since it was changed can\'t be opened here.', ['event' => 'vault.public_key_changed']);
                $row->forceFill(['public_key' => $public])->save();
            }
        }
    }

    /** Whether a stored file needs no storing again: it opens, or, while it can't be opened to see, its bytes are those that were stored. */
    private function isKept(StoredFile $file): bool
    {
        return $this->isLocked($file) ? self::store()->matches($file->encrypted_sha256) : $this->opens($file);
    }

    /**
     * Check that a stored file opens to its plain SHA-256, decrypting it all
     * but keeping nothing.
     *
     * @throws VaultException
     * @throws VaultLocked
     */
    public function check(StoredFile $file): void
    {
        $this->read($file, null);
    }

    /**
     * Whether a stored file opens to its plain SHA-256.
     *
     * @throws VaultLocked it can't be said while the vault is locked
     */
    public function opens(StoredFile $file): bool
    {
        try {
            $this->check($file);

            return true;
        } catch (VaultException) {
            return false;
        }
    }

    /**
     * Hand a stored file's plain bytes to $sink, chunk by chunk, only after
     * the whole file has been checked.
     *
     * @param  callable(string): void  $sink
     *
     * @throws VaultException
     */
    public function open(StoredFile $file, callable $sink): void
    {
        $this->check($file);
        $this->read($file, $sink);
    }

    /**
     * The second half of open(), for a response sent after check() passed:
     * the file is decrypted again, chunk by chunk, each chunk authenticated
     * before $sink gets it.
     *
     * @param  callable(string): void  $sink
     *
     * @throws VaultException
     */
    public function stream(StoredFile $file, callable $sink): void
    {
        $this->read($file, $sink);
    }

    /**
     * A stored file's plain bytes, checked. For the package and the download
     * of a year's documents, which hand them on one file at a time.
     *
     * @throws VaultException
     */
    public function bytes(StoredFile $file): string
    {
        $bytes = '';
        $this->read($file, static function (string $chunk) use (&$bytes): void {
            $bytes .= $chunk;
        });

        return $bytes;
    }

    /**
     * Delete the stored files with these ids that no attachment and no
     * document uses, once the change that stopped using them is saved (at
     * once outside a change).
     *
     * @param  list<int|null>  $ids
     */
    public function forgetUnused(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids))));

        if ($ids === []) {
            return;
        }

        DB::afterCommit(static function () use ($ids): void {
            foreach ($ids as $id) {
                $used = DB::table('attachments')->where('stored_file_id', $id)->exists()
                    || DB::table('tax_documents')->where('stored_file_id', $id)->exists();

                if ($used) {
                    continue;
                }

                $file = StoredFile::query()->find($id);

                if ($file === null) {
                    continue;
                }

                $hash = $file->encrypted_sha256;
                $file->delete();
                self::store()->delete($hash);
            }
        });
    }

    /**
     * Delete encrypted files in the store that no row names and that are
     * older than an hour (left by a put or an upgrade that was stopped
     * halfway). Returns how many.
     */
    public function sweepOrphans(): int
    {
        $store = self::store();
        $known = array_flip(StoredFile::query()->pluck('encrypted_sha256')->all());
        $swept = 0;

        foreach ($store->hashes() as $hash) {
            if (isset($known[$hash])) {
                continue;
            }

            $path = $store->path($hash);

            if ((int) @filemtime($path) < Clock::utc()->getTimestamp() - self::ORPHAN_AFTER && $store->delete($hash)) {
                $swept++;
            }
        }

        return $swept;
    }

    /**
     * Decrypt a stored file, checking it on the way: the file must match its
     * name, its keys must open, every chunk must authenticate and the whole
     * must hash to the plain SHA-256. The one place every reader comes
     * through, and so the one that says the vault is locked.
     *
     * @param  (callable(string): void)|null  $sink
     *
     * @throws VaultException
     * @throws VaultLocked
     */
    private function read(StoredFile $file, ?callable $sink): void
    {
        if ($file->cipher !== VaultCrypto::CIPHER || $file->chunk_bytes !== VaultCrypto::CHUNK) {
            throw new VaultException('stored with a cipher this version does not read');
        }

        $vaultKey = $this->keys->open($file->vault_key_id);

        if ($vaultKey === null) {
            if ($this->isLocked($file)) {
                throw new VaultLocked;
            }

            throw new VaultException('its vault key does not open with this install\'s key');
        }

        $fileKey = $file->sealed_while_locked === null
            ? VaultCrypto::openFileKey($file->wrapped_file_key, $vaultKey, $file->encrypted_sha256, $file->plain_sha256)
            : VaultCrypto::openFileKeySealedTo($file->wrapped_file_key, $vaultKey, $file->encrypted_sha256, $file->plain_sha256);
        $header = base64_decode($file->stream_header, true);

        if ($fileKey === null || $header === false) {
            throw new VaultException('its file key does not open');
        }

        try {
            $this->checkFile($file->encrypted_sha256, $fileKey, $header, $file->plain_sha256, $sink);
        } finally {
            sodium_memzero($fileKey);
        }
    }

    /**
     * @param  (callable(string): void)|null  $sink
     *
     * @throws VaultException
     */
    private function checkFile(string $encryptedSha256, #[\SensitiveParameter] string $fileKey, string $header, string $plainSha256, ?callable $sink = null): void
    {
        $store = self::store();

        if (! $store->has($encryptedSha256)) {
            throw new VaultException('missing from the data folder');
        }

        // The encrypted bytes must still have their name's SHA-256 (a changed byte fails here, or in the decrypt below).
        if (! $store->matches($encryptedSha256)) {
            Log::warning('A stored file no longer matches its name.', ['event' => 'vault.damaged']);

            throw new VaultException('damaged: it no longer matches its name');
        }

        $in = @fopen($store->path($encryptedSha256), 'rb');

        if ($in === false) {
            throw new VaultException('could not be read');
        }

        try {
            $result = VaultCrypto::decrypt($in, $fileKey, $header, $sink);
        } finally {
            fclose($in);
        }

        if (! hash_equals($plainSha256, $result['plain_sha256'])) {
            Log::warning('A stored file did not open to its checksum.', ['event' => 'vault.checksum_mismatch']);

            throw new VaultException('does not match its checksum');
        }
    }

    /** A scratch file for encrypted bytes only, in the data folder's tmp. */
    private function scratchFile(): string
    {
        $folder = DataDirectory::path('tmp');

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new VaultException('The data folder\'s tmp folder could not be made.');
        }

        $previous = umask(0077);

        try {
            $path = $folder.DIRECTORY_SEPARATOR.'.anvil-vault-'.bin2hex(random_bytes(8)).'.tmp';
            $handle = @fopen($path, 'xb');
        } finally {
            umask($previous);
        }

        if ($handle === false) {
            throw new VaultException('A scratch file could not be made in the data folder.');
        }

        fclose($handle);

        return $path;
    }
}

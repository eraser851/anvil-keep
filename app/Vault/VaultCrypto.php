<?php

namespace App\Vault;

use SodiumException;

/**
 * The vault's cryptography (Keep 0.6, KEEP_0.6_PLAN.md section B, decision
 * Z7), all of it from PHP's sodium extension (libsodium), the same library and
 * the same constructions as the shared platform's backups
 * (Anvil\Platform\Backup\BackupCrypto, BackupSealer). No primitive is made
 * here; this class only chooses and joins libsodium's.
 *
 * Three keys, each 256 bits:
 *
 *  1. The install's wrapping key: derived from the application key (APP_KEY,
 *     or app.key in the data folder) with crypto_kdf_derive_from_key (BLAKE2b),
 *     subkey 1, context "KeepVlt1". It is never stored.
 *  2. The vault key: 32 random bytes, made the first time a file is stored.
 *     Stored only sealed under (1) with XChaCha20-Poly1305-IETF (crypto_aead_
 *     xchacha20poly1305_ietf), a fresh random 24-byte nonce, and fixed
 *     associated data, in vault_keys.wrapped_key.
 *  3. A file key per stored file: 32 random bytes (crypto_secretstream_
 *     xchacha20poly1305_keygen), used for that one file only. Stored sealed
 *     under (2) the same way, with associated data that names the encrypted
 *     file's SHA-256 and the plain file's, so a wrapped key moved to another
 *     row does not open.
 *
 * A file's bytes are encrypted with crypto_secretstream_xchacha20poly1305 in
 * chunks of 64 KiB (each chunk 17 bytes longer once encrypted), the last
 * marked FINAL, so a file is never whole in memory and a cut, reordered,
 * repeated or changed chunk fails. The stream's 24-byte header goes in the
 * database (stored_files.stream_header), not in the file.
 *
 * Why no nonce repeats: every file key encrypts exactly one stream (a file
 * stored again gets a new key), and inside a stream libsodium derives each
 * chunk's nonce from the header's random 192-bit start and a counter, rekeying
 * before the counter could wrap. Every sealed key uses a fresh random 192-bit
 * nonce, so the chance of two alike is negligible however many are made.
 *
 * With the documents passphrase on (Keep 0.7, KEEP_0.7_PLAN.md section C,
 * decisions H10 to H13), (1) is not used and the vault key is sealed twice,
 * the same way, each with associated data of its own:
 *
 *  - under a key from the passphrase: Argon2id (crypto_pwhash, version 1.3)
 *    with a random 16-byte salt and the cost recorded with it;
 *  - under a key from the recovery key's 160 random bits: BLAKE2b
 *    (crypto_generichash) keyed with them, over a fixed context. Random bits
 *    need no slow derivation.
 *
 * The vault key also makes a key pair (crypto_box_seed_keypair, its seed a
 * BLAKE2b keyed with the vault key). A file added while the vault is locked
 * has its file key and its two SHA-256 names sealed to the public half
 * (crypto_box_seal), which anyone can do and only the vault key can undo.
 */
final class VaultCrypto
{
    /** Plain bytes per chunk. */
    public const CHUNK = 65536;

    /** What stored_files.cipher says for a file made by this class. */
    public const CIPHER = 'secretstream-xchacha20poly1305-64k';

    /** What vault_keys.wrapping says: sealed under a key derived from the application key. */
    public const WRAPPING = 'install-secret-v1';

    /** What vault_keys.wrapping says with the passphrase on: sealed under the passphrase and, beside it, under the recovery key. */
    public const PASSPHRASE_WRAPPING = 'passphrase-v1';

    /** Random bytes in a recovery key: 160 bits. */
    public const RECOVERY_BYTES = 20;

    /** vault_keys.parameters with the passphrase on. The salt and the cost have columns of their own. */
    public const PASSPHRASE_PARAMETERS = [
        'passphrase' => 'crypto_pwhash (Argon2id 1.3)',
        'recovery' => 'crypto_generichash (BLAKE2b), keyed with the recovery key',
        'recovery_context' => self::RECOVERY_CONTEXT,
        'public_key' => 'crypto_box_seed_keypair, from crypto_generichash keyed with the vault key',
        'seal' => 'crypto_aead_xchacha20poly1305_ietf',
    ];

    /** The derivation's parameters, as vault_keys.parameters records them. */
    public const PARAMETERS = [
        'kdf' => 'crypto_kdf_derive_from_key (BLAKE2b)',
        'subkey_id' => self::KDF_SUBKEY,
        'context' => self::KDF_CONTEXT,
        'from' => 'the application key',
        'seal' => 'crypto_aead_xchacha20poly1305_ietf',
    ];

    /** crypto_kdf's 8-byte context. */
    private const KDF_CONTEXT = 'KeepVlt1';

    private const KDF_SUBKEY = 1;

    private const VAULT_KEY_CONTEXT = 'anvil-keep/vault-key/v1';

    private const FILE_KEY_CONTEXT = 'anvil-keep/file-key/v1|';

    private const PASSPHRASE_WRAP_CONTEXT = 'anvil-keep/vault-key/passphrase/v1';

    private const RECOVERY_WRAP_CONTEXT = 'anvil-keep/vault-key/recovery/v1';

    private const RECOVERY_CONTEXT = 'anvil-keep/recovery-key/v1';

    private const BOX_CONTEXT = 'anvil-keep/vault-box/v1';

    /**
     * The install's wrapping key, from its application key ("base64:…" or the
     * key as text).
     *
     * @throws VaultException there is no application key
     */
    public static function installKey(#[\SensitiveParameter] string $appKey): string
    {
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;

        if ($raw === false || $raw === '') {
            throw new VaultException('This install has no application key, so its documents can\'t be opened or stored.');
        }

        $master = strlen($raw) === SODIUM_CRYPTO_KDF_KEYBYTES ? $raw : sodium_crypto_generichash($raw, '', SODIUM_CRYPTO_KDF_KEYBYTES);

        return sodium_crypto_kdf_derive_from_key(32, self::KDF_SUBKEY, self::KDF_CONTEXT, $master);
    }

    /** A new random 256-bit key (a vault key or a file key). */
    public static function newKey(): string
    {
        return sodium_crypto_secretstream_xchacha20poly1305_keygen();
    }

    public static function sealVaultKey(#[\SensitiveParameter] string $vaultKey, #[\SensitiveParameter] string $installKey): string
    {
        return self::seal($vaultKey, $installKey, self::VAULT_KEY_CONTEXT);
    }

    /** The vault key, or null when the install key is not the one it was sealed under (or the row was changed). */
    public static function openVaultKey(string $sealed, #[\SensitiveParameter] string $installKey): ?string
    {
        return self::open($sealed, $installKey, self::VAULT_KEY_CONTEXT);
    }

    public static function sealFileKey(#[\SensitiveParameter] string $fileKey, #[\SensitiveParameter] string $vaultKey, string $encryptedSha256, string $plainSha256): string
    {
        return self::seal($fileKey, $vaultKey, self::FILE_KEY_CONTEXT.$encryptedSha256.'|'.$plainSha256);
    }

    public static function openFileKey(string $sealed, #[\SensitiveParameter] string $vaultKey, string $encryptedSha256, string $plainSha256): ?string
    {
        return self::open($sealed, $vaultKey, self::FILE_KEY_CONTEXT.$encryptedSha256.'|'.$plainSha256);
    }

    /**
     * The 32-byte key a passphrase makes. It takes $memlimit bytes outside
     * PHP's own memory limit: only App\Vault\DerivationTurn may let it run.
     *
     * @throws SodiumException this computer can't give the memory
     */
    public static function passphraseKey(#[\SensitiveParameter] string $passphrase, string $salt, int $opslimit, int $memlimit): string
    {
        return sodium_crypto_pwhash(32, $passphrase, $salt, $opslimit, $memlimit, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    /** The 32-byte key a recovery key's random bytes make. */
    public static function recoveryKey(#[\SensitiveParameter] string $random): string
    {
        return sodium_crypto_generichash(self::RECOVERY_CONTEXT, $random, 32);
    }

    public static function sealVaultKeyByPassphrase(#[\SensitiveParameter] string $vaultKey, #[\SensitiveParameter] string $passphraseKey): string
    {
        return self::seal($vaultKey, $passphraseKey, self::PASSPHRASE_WRAP_CONTEXT);
    }

    public static function openVaultKeyByPassphrase(string $sealed, #[\SensitiveParameter] string $passphraseKey): ?string
    {
        return self::open($sealed, $passphraseKey, self::PASSPHRASE_WRAP_CONTEXT);
    }

    public static function sealVaultKeyByRecovery(#[\SensitiveParameter] string $vaultKey, #[\SensitiveParameter] string $recoveryKey): string
    {
        return self::seal($vaultKey, $recoveryKey, self::RECOVERY_WRAP_CONTEXT);
    }

    public static function openVaultKeyByRecovery(string $sealed, #[\SensitiveParameter] string $recoveryKey): ?string
    {
        return self::open($sealed, $recoveryKey, self::RECOVERY_WRAP_CONTEXT);
    }

    /** The public half of the vault key's key pair, as vault_keys.public_key keeps it (base64). */
    public static function publicKey(#[\SensitiveParameter] string $vaultKey): string
    {
        $pair = self::keyPair($vaultKey);
        $public = sodium_crypto_box_publickey($pair);
        sodium_memzero($pair);

        return base64_encode($public);
    }

    /**
     * A file key sealed to the public half, its file's two names beside it.
     *
     * @throws VaultException the public half is not one
     */
    public static function sealFileKeyTo(string $publicKey, #[\SensitiveParameter] string $fileKey, string $encryptedSha256, string $plainSha256): string
    {
        $public = base64_decode($publicKey, true);

        if ($public === false || strlen($public) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new VaultException('The vault\'s public key is damaged. Unlock the vault, then add the file again.');
        }

        return base64_encode(sodium_crypto_box_seal($fileKey.hex2bin($encryptedSha256).hex2bin($plainSha256), $public));
    }

    /** The file key, or null when it was not sealed to this vault key's public half, or for another file. */
    public static function openFileKeySealedTo(string $sealed, #[\SensitiveParameter] string $vaultKey, string $encryptedSha256, string $plainSha256): ?string
    {
        $bytes = base64_decode($sealed, true);

        if ($bytes === false) {
            return null;
        }

        $pair = self::keyPair($vaultKey);

        try {
            $opened = sodium_crypto_box_seal_open($bytes, $pair);
        } catch (SodiumException) {
            return null;
        } finally {
            sodium_memzero($pair);
        }

        if ($opened === false || strlen($opened) !== 96 || ! hash_equals(hex2bin($encryptedSha256).hex2bin($plainSha256), substr($opened, 32))) {
            return null;
        }

        $fileKey = substr($opened, 0, 32);
        sodium_memzero($opened);

        return $fileKey;
    }

    /** The half of a secret the server keeps: the secret sealed under a key only the browser gets. */
    public static function sealHalf(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $browserKey, string $context): string
    {
        return self::seal($secret, $browserKey, $context);
    }

    public static function openHalf(string $sealed, #[\SensitiveParameter] string $browserKey, string $context, int $length = 32): ?string
    {
        return self::open($sealed, $browserKey, $context, $length);
    }

    private static function keyPair(#[\SensitiveParameter] string $vaultKey): string
    {
        return sodium_crypto_box_seed_keypair(sodium_crypto_generichash(self::BOX_CONTEXT, $vaultKey, SODIUM_CRYPTO_BOX_SEEDBYTES));
    }

    /**
     * Encrypt everything read from $in into $out.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @return array{header: string, plain_sha256: string, plain_bytes: int, encrypted_bytes: int}
     *
     * @throws VaultException
     */
    public static function encrypt($in, $out, #[\SensitiveParameter] string $fileKey): array
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($fileKey);
        $hash = hash_init('sha256');
        $plain = 0;
        $written = 0;

        try {
            $current = self::readChunk($in);

            // One chunk ahead, so the last one can be marked FINAL.
            while (true) {
                $next = $current === '' ? '' : self::readChunk($in);
                $final = $next === '';
                hash_update($hash, $current);
                $plain += strlen($current);
                $sealed = sodium_crypto_secretstream_xchacha20poly1305_push(
                    $state,
                    $current,
                    '',
                    $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
                );

                if (@fwrite($out, $sealed) !== strlen($sealed)) {
                    throw new VaultException('An encrypted file could not be written to the data folder. Check that there is free space.');
                }

                $written += strlen($sealed);

                if ($final) {
                    break;
                }

                $current = $next;
            }
        } finally {
            sodium_memzero($state);
        }

        return ['header' => $header, 'plain_sha256' => hash_final($hash), 'plain_bytes' => $plain, 'encrypted_bytes' => $written];
    }

    /**
     * Decrypt everything read from $in. Each chunk is authenticated before it
     * is handed to $sink; a chunk that fails, a stream with nothing after its
     * FINAL chunk missing (cut short) or bytes after it, all throw.
     *
     * @param  resource  $in
     * @param  (callable(string): void)|null  $sink  gets the plain bytes chunk by chunk; null only works them out
     * @return array{plain_sha256: string, plain_bytes: int}
     *
     * @throws VaultException
     */
    public static function decrypt($in, #[\SensitiveParameter] string $fileKey, string $header, ?callable $sink = null): array
    {
        if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new VaultException('broken header');
        }

        try {
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $fileKey);
        } catch (SodiumException) {
            throw new VaultException('wrong key');
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        $finished = false;
        $size = self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

        try {
            while (true) {
                $chunk = self::readChunk($in, $size);

                if ($chunk === '') {
                    break;
                }

                if ($finished) {
                    throw new VaultException('bytes after the end');
                }

                $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);

                if ($opened === false) {
                    throw new VaultException('a chunk failed');
                }

                [$plain, $tag] = $opened;
                $finished = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                hash_update($hash, $plain);
                $bytes += strlen($plain);

                if ($sink !== null && $plain !== '') {
                    $sink($plain);
                }
            }
        } catch (SodiumException) {
            throw new VaultException('a chunk failed');
        } finally {
            sodium_memzero($state);
        }

        if (! $finished) {
            throw new VaultException('cut short');
        }

        return ['plain_sha256' => hash_final($hash), 'plain_bytes' => $bytes];
    }

    /** "base64(nonce . sealed)". */
    private static function seal(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $key, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret, $context, $nonce, $key));
    }

    private static function open(string $sealed, #[\SensitiveParameter] string $key, string $context, int $length = 32): ?string
    {
        $bytes = base64_decode($sealed, true);
        $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if ($bytes === false || strlen($bytes) !== $nonceBytes + $length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES || strlen($key) !== 32) {
            return null;
        }

        try {
            $opened = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes, $nonceBytes), $context, substr($bytes, 0, $nonceBytes), $key);
        } catch (SodiumException) {
            return null;
        }

        return $opened === false ? null : $opened;
    }

    /**
     * Up to $size bytes from a stream, fewer only at its end.
     *
     * @param  resource  $stream
     *
     * @throws VaultException
     */
    private static function readChunk($stream, int $size = self::CHUNK): string
    {
        $chunk = '';

        while (strlen($chunk) < $size && ! feof($stream)) {
            $part = fread($stream, $size - strlen($chunk));

            if ($part === false) {
                throw new VaultException('A file could not be read.');
            }

            if ($part === '') {
                // fread() on a stream can return nothing before feof() says so; one more look settles it.
                if (feof($stream)) {
                    break;
                }

                continue;
            }

            $chunk .= $part;
        }

        return $chunk;
    }
}

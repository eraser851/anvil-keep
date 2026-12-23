<?php

namespace App\Vault;

use Anvil\Platform\Backup\KdfParams;
use App\History\Action;
use App\History\History;
use App\Models\User;
use App\Models\VaultKey;
use App\People\People;
use App\People\RefusedByRole;
use App\Support\KeepException;
use Closure;
use SensitiveParameter;

/**
 * Whether a passphrase, or a recovery key, opens the vault (Keep 0.7, H12):
 * the one way to ask, for unlocking and for changing the passphrase alike, so
 * that every wrong one is counted, waited for and in the history.
 */
final class PassphraseCheck
{
    public function __construct(
        private readonly VaultKeys $keys,
        private readonly DerivationTurn $turn,
        private readonly WrongTries $tries,
        private readonly People $people,
    ) {}

    /** Seconds until this person, at this address, may try again; 0 when they may now. For the page. */
    public function wait(User $user, ?string $address): int
    {
        return $this->tries->wait($user, $address);
    }

    /**
     * The vault keys the passphrase opens.
     *
     * @return non-empty-array<int, string> by vault key id
     *
     * @throws UnlockRefused wrong, too soon after a wrong one, or another passphrase is being checked
     * @throws PassphraseRefused nothing was typed ("passphrase")
     * @throws RefusedByRole a viewer
     * @throws KeepException the passphrase is off
     */
    public function byPassphrase(User $user, ?string $address, #[SensitiveParameter] string $passphrase): array
    {
        $this->mayOpen($user);

        if ($passphrase === '') {
            throw new PassphraseRefused(['passphrase' => 'Type the passphrase.']);
        }

        return $this->counted($user, $address, false, function () use ($passphrase): array {
            $opened = [];
            $made = [];

            foreach ($this->rows() as $row) {
                $kdf = json_decode((string) $row->kdf, true);
                $salt = base64_decode((string) $row->salt, true);
                $ops = (int) ($kdf['opslimit'] ?? 0);
                $memory = (int) ($kdf['memlimit'] ?? 0);

                if (($kdf['algorithm'] ?? null) !== 'argon2id13' || $salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES || ! KdfParams::acceptable($ops, $memory)) {
                    throw new KeepException('How the passphrase opens the vault is damaged in the database. The recovery key may still open it; so does restoring a backup.');
                }

                $made[$row->salt.$row->kdf] ??= $this->turn->derive($passphrase, $salt, new KdfParams($ops, $memory));
                $opened[$row->id] = VaultCrypto::openVaultKeyByPassphrase($row->wrapped_key, $made[$row->salt.$row->kdf]->key());
            }

            return $opened;
        });
    }

    /**
     * The same with the recovery key, as typed.
     *
     * @return non-empty-array<int, string>
     *
     * @throws UnlockRefused
     * @throws PassphraseRefused it can't be a recovery key ("recovery_key"); this is not counted as a wrong one
     * @throws RefusedByRole
     * @throws KeepException
     */
    public function byRecoveryKey(User $user, ?string $address, #[SensitiveParameter] string $typed): array
    {
        $this->mayOpen($user);
        $recovery = RecoveryKey::read($typed) ?? throw new PassphraseRefused(['recovery_key' => 'A recovery key is eight groups of four letters and digits. Look again at the one you kept.']);

        return $this->counted($user, $address, true, function () use ($recovery): array {
            $opened = [];

            foreach ($this->rows() as $row) {
                $opened[$row->id] = VaultCrypto::openVaultKeyByRecovery((string) $row->recovery_wrapped_key, $recovery->key());
            }

            return $opened;
        });
    }

    /**
     * @param  Closure(): array<int, string|null>  $open
     * @return non-empty-array<int, string>
     */
    private function counted(User $user, ?string $address, bool $recovery, Closure $open): array
    {
        $this->refuseTooSoon($user, $address);

        return $this->turn->run(function () use ($user, $address, $recovery, $open): array {
            // Again, now that it is this request's turn: one before it may have been wrong.
            $this->refuseTooSoon($user, $address);
            $keys = $open();

            if ($keys !== [] && ! in_array(null, $keys, true)) {
                $this->tries->forget($user, $address);

                return $keys;
            }

            $wait = $this->tries->wrong($user, $address);
            History::record(Action::VAULT_UNLOCK_FAILED, 'vault', null, null, ['with' => $recovery ? 'recovery_key' : 'passphrase', 'wait' => $wait], ['user_id' => $user->id]);

            throw UnlockRefused::wrong($recovery, $wait);
        });
    }

    private function refuseTooSoon(User $user, ?string $address): void
    {
        $wait = $this->tries->wait($user, $address);

        if ($wait > 0) {
            throw UnlockRefused::wait($wait);
        }
    }

    private function mayOpen(User $user): void
    {
        $role = $this->people->role($user);

        if ($role?->mayOpenFiles() !== true) {
            throw new RefusedByRole($role, 'files');
        }
    }

    /** @return iterable<VaultKey> */
    private function rows(): iterable
    {
        $rows = $this->keys->behindThePassphrase();

        return $rows->isEmpty() ? throw new KeepException('The documents passphrase is off, so the vault isn\'t locked.') : $rows;
    }
}

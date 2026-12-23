<?php

namespace App\Vault;

use Anvil\Core\Clock;
use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupStore;
use App\History\Action;
use App\History\History;
use App\Models\Attachment;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\User;
use App\Models\VaultKey;
use App\People\People;
use App\People\RefusedByRole;
use App\People\Role;
use App\Support\KeepException;
use App\Support\Saving;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;
use LogicException;
use SensitiveParameter;

/**
 * The documents passphrase (Keep 0.7, KEEP_0.7_PLAN.md section C, decisions
 * H9 to H15): turning it on, changing it, a new recovery key, turning it off.
 *
 * It changes only how the vault key is sealed (VaultCrypto); no file is
 * touched. Turning it on, changing it with the present passphrase, making a
 * recovery key and turning it off are the owner's (Settings › Documents
 * passphrase is the owner's page, H15). Whoever may open files and holds the
 * recovery key may set a new passphrase with it, where the vault is unlocked
 * (mockup documents-recover): the recovery key opens everything already.
 * App\Vault\PassphraseSetup is the two steps of turning it on,
 * App\Vault\VaultUnlock an unlocked session.
 *
 * Changing it or turning it off ends every session's unlock: each names the
 * passphrase's seal it was made with (VaultKeys::passphraseMark()).
 */
final class Passphrase
{
    /** Said in bold wherever it is turned on, and on the printed key: word for word (plan section C). */
    public const KEY_LOSS = 'If you forget the passphrase and lose the recovery key, your documents can\'t be opened by anyone: not by you, not by Keep, not by anyone who works on it.';

    /** Typed to go on. */
    public const UNDERSTAND = 'I understand';

    public const MIN_CHARACTERS = 16;

    private const MAX_BYTES = 1024;

    public function __construct(
        private readonly VaultKeys $keys,
        private readonly Vault $vault,
        private readonly PassphraseCheck $check,
        private readonly DerivationTurn $turn,
        private readonly OldWraps $oldWraps,
        private readonly AttachmentUpgrade $upgrade,
        private readonly BackupStore $backups,
        private readonly People $people,
    ) {}

    public function isOn(): bool
    {
        return $this->keys->passphraseMark() !== null;
    }

    public function status(): PassphraseStatus
    {
        $row = $this->keys->behindThePassphrase()->last();

        return new PassphraseStatus(
            on: $row !== null,
            since: $row?->passphrase_on_at,
            recoveryMadeAt: $row?->recovery_made_at,
            documents: TaxDocument::query()->kept()->whereNotNull('stored_file_id')->count(),
            attachments: Attachment::query()->whereNotNull('stored_file_id')->count(),
            waiting: StoredFile::query()->whereNotNull('sealed_while_locked')->count(),
            inTheClear: $this->upgrade->pending()['plain_left'],
            oldWraps: $row === null ? null : $this->oldWraps->state(),
        );
    }

    /**
     * What is wrong with a new passphrase, by field (H15); nothing when it will do.
     *
     * @return array<string, string> "passphrase", "again"
     */
    public function problems(#[SensitiveParameter] string $passphrase, #[SensitiveParameter] string $again): array
    {
        // A space at either end is part of it, but does not make it longer.
        $length = mb_strlen(trim($passphrase));
        $owner = $this->people->owner();
        $problems = [];

        if ($length < self::MIN_CHARACTERS) {
            $problems['passphrase'] = $passphrase === ''
                ? 'Type a passphrase of at least '.self::MIN_CHARACTERS.' characters.'
                : sprintf('It has %d %s; it needs at least %d.', $length, $length === 1 ? 'character' : 'characters', self::MIN_CHARACTERS);
        } elseif (strlen($passphrase) > self::MAX_BYTES) {
            $problems['passphrase'] = 'It is too long.';
        } elseif ($owner !== null && Hash::check($passphrase, (string) $owner->getAuthPassword())) {
            $problems['passphrase'] = 'It can\'t be the owner\'s sign-in password. Choose another.';
        }

        if (! isset($problems['passphrase']) && ! hash_equals($passphrase, $again)) {
            $problems['again'] = 'The two aren\'t the same. Type it again.';
        }

        return $problems;
    }

    /**
     * Turn it on: the vault key sealed under the passphrase and under the
     * recovery key, in place of the install key's seal. Files still in the
     * clear from before 0.6 are encrypted first, as far as they can be.
     *
     * @return array<int, string> the vault keys, for the session that turned it on
     *
     * @throws RefusedByRole anyone but the owner
     * @throws KeepException it is on already, or a backup is running
     */
    public function turnOn(User $owner, PassphraseKey $passphrase, RecoveryKey $recovery): array
    {
        $this->requireOwner($owner);
        $this->requireOff();
        $this->upgrade->run();

        // Not while a backup is being made: it may have read the vault key already, for its secrets.
        $keys = $this->whileNoBackupRuns(fn (): array => $this->changingKeys(fn (): array => Saving::run(function () use ($owner, $passphrase, $recovery): array {
            $this->requireOff();
            $keys = [];
            $now = Clock::utc();

            foreach (VaultKey::query()->orderBy('id')->lockForUpdate()->get() as $row) {
                // One that doesn't open here (Z9) is not this install's to seal again.
                $opened = $this->keys->open($row);

                if ($opened !== null) {
                    $keys[$row->id] = $opened;
                    $this->seal($row, $opened, $passphrase, $recovery, ['passphrase_on_at' => $now]);
                }
            }

            if ($keys === []) {
                // No file has been stored yet: the key is made behind the passphrase from the start.
                $row = new VaultKey;
                $key = VaultCrypto::newKey();
                $this->seal($row, $key, $passphrase, $recovery, ['passphrase_on_at' => $now]);
                $keys[$row->id] = $key;
            }

            History::record(Action::VAULT_PASSPHRASE_ON, 'vault', null, null, ['files' => StoredFile::query()->whereIn('vault_key_id', array_keys($keys))->count()], ['user_id' => $owner->id]);

            return $keys;
        })));

        $this->keys->forget();
        $this->oldWraps->erase();

        return $keys;
    }

    /**
     * Change the passphrase: the owner with the present one, or whoever may
     * open files with the recovery key. Every session's unlock ends, this
     * one's too. No file is touched.
     *
     * @return array<int, string> the vault keys, for a page that goes on to unlock
     *
     * @throws PassphraseRefused by field
     * @throws UnlockRefused
     * @throws RefusedByRole anyone but the owner without the recovery key; a viewer with it
     * @throws KeepException
     */
    public function change(User $user, ?string $address, #[SensitiveParameter] string $current, #[SensitiveParameter] string $new, #[SensitiveParameter] string $again, bool $withRecoveryKey = false): array
    {
        if (! $withRecoveryKey) {
            $this->requireOwner($user);
        }

        $problems = $this->problems($new, $again);

        if ($problems !== []) {
            throw new PassphraseRefused(array_combine(array_map(static fn (string $field): string => $field === 'passphrase' ? 'new_passphrase' : $field, array_keys($problems)), $problems));
        }

        $before = $this->keys->passphraseMark();
        $keys = $withRecoveryKey ? $this->check->byRecoveryKey($user, $address, $current) : $this->check->byPassphrase($user, $address, $current);
        $made = $this->turn->forNew($new);

        $this->changingKeys(fn () => Saving::run(function () use ($user, $keys, $made, $before, $withRecoveryKey): void {
            foreach ($this->rowsAsTheyWere($before) as $row) {
                $this->seal($row, $keys[$row->id], $made, null);
            }

            History::record(Action::VAULT_PASSPHRASE_CHANGED, 'vault', null, null, ['with' => $withRecoveryKey ? 'recovery_key' : 'passphrase'], ['user_id' => $user->id]);
        }));

        $this->keys->forget();
        $this->oldWraps->erase();

        return $keys;
    }

    /**
     * A new recovery key; the one before it stops working at once. It is
     * returned to be shown, once, and is in no other place. The vault must be
     * unlocked, and stays so.
     *
     * @throws RefusedByRole anyone but the owner
     * @throws VaultLocked
     * @throws KeepException the passphrase is off
     */
    public function newRecoveryKey(User $owner): RecoveryKey
    {
        $this->requireOwner($owner);
        $before = $this->requireUnlocked();
        $recovery = RecoveryKey::make();

        $this->changingKeys(fn () => Saving::run(function () use ($owner, $before, $recovery): void {
            foreach ($this->rowsAsTheyWere($before) as $row) {
                $this->seal($row, $this->unlocked($row), null, $recovery);
            }

            History::record(Action::VAULT_RECOVERY_KEY_MADE, 'vault', null, null, null, ['user_id' => $owner->id]);
        }));

        $this->oldWraps->erase();

        return $recovery;
    }

    /**
     * Turn it off: the vault key sealed under the install's own key again, as
     * in 0.6, and both other seals gone. The vault must be unlocked.
     *
     * @throws RefusedByRole anyone but the owner
     * @throws VaultLocked
     * @throws KeepException the passphrase is off, or this install has no application key
     */
    public function turnOff(User $owner): void
    {
        $this->requireOwner($owner);
        $before = $this->requireUnlocked();
        $this->vault->settle();

        try {
            $installKey = $this->keys->installKey();
        } catch (VaultException $e) {
            throw new KeepException($e->getMessage());
        }

        $this->changingKeys(fn () => Saving::run(function () use ($owner, $before, $installKey): void {
            foreach ($this->rowsAsTheyWere($before) as $row) {
                $row->forceFill([
                    'wrapped_key' => VaultCrypto::sealVaultKey($this->unlocked($row), $installKey),
                    'wrapping' => VaultCrypto::WRAPPING,
                    'parameters' => self::json(VaultCrypto::PARAMETERS),
                    'rewrapped_at' => Clock::utc(),
                    'recovery_wrapped_key' => null,
                    'salt' => null,
                    'kdf' => null,
                    'public_key' => null,
                    'passphrase_on_at' => null,
                    'recovery_made_at' => null,
                    'old_wraps_erased_at' => null,
                ])->save();
            }

            History::record(Action::VAULT_PASSPHRASE_OFF, 'vault', null, null, null, ['user_id' => $owner->id]);
        }));

        $this->keys->forget();
        // The passphrase itself could be guessed at from its old seal, and may be used elsewhere.
        $this->oldWraps->erase();
    }

    /**
     * Whether this is the recovery key in use: for its printed sheet and its file, asked for from the page
     * that shows a new one (nothing else has it). The owner's, and 160 random bits, so not counted as a try.
     *
     * @throws RefusedByRole anyone but the owner
     */
    public function isRecoveryKey(User $owner, RecoveryKey $recovery): bool
    {
        $this->requireOwner($owner);
        $rows = $this->keys->behindThePassphrase();

        return $rows->isNotEmpty() && $rows->every(static fn (VaultKey $row): bool => VaultCrypto::openVaultKeyByRecovery((string) $row->recovery_wrapped_key, $recovery->key()) !== null);
    }

    /** @throws RefusedByRole */
    public function requireOwner(User $user): void
    {
        $role = $this->people->role($user);

        if ($role !== Role::Owner) {
            throw new RefusedByRole($role, 'owner');
        }
    }

    /** @throws KeepException */
    public function requireOff(): void
    {
        if ($this->isOn()) {
            throw new KeepException('The documents passphrase is on already.');
        }
    }

    /**
     * Seal a row's vault key under what is given, and see that it opens again
     * before it is saved: this is the only thing that opens the documents.
     *
     * @param  array<string, mixed>  $more
     */
    private function seal(VaultKey $row, #[SensitiveParameter] string $vaultKey, ?PassphraseKey $passphrase, ?RecoveryKey $recovery, array $more = []): void
    {
        $now = Clock::utc();
        $values = $more + [
            'wrapping' => VaultCrypto::PASSPHRASE_WRAPPING,
            'parameters' => self::json(VaultCrypto::PASSPHRASE_PARAMETERS),
            'public_key' => VaultCrypto::publicKey($vaultKey),
            'rewrapped_at' => $now,
            'old_wraps_erased_at' => null,
        ];

        if ($passphrase !== null) {
            $values['wrapped_key'] = VaultCrypto::sealVaultKeyByPassphrase($vaultKey, $passphrase->key());
            $values['salt'] = base64_encode($passphrase->salt);
            $values['kdf'] = $passphrase->kdf();
            self::assertSame($vaultKey, VaultCrypto::openVaultKeyByPassphrase($values['wrapped_key'], $passphrase->key()));
        }

        if ($recovery !== null) {
            $values['recovery_wrapped_key'] = VaultCrypto::sealVaultKeyByRecovery($vaultKey, $recovery->key());
            $values['recovery_made_at'] = $now;
            self::assertSame($vaultKey, VaultCrypto::openVaultKeyByRecovery($values['recovery_wrapped_key'], $recovery->key()));
        }

        $row->forceFill($values)->save();
    }

    private static function assertSame(#[SensitiveParameter] string $key, #[SensitiveParameter] ?string $opened): void
    {
        if ($opened === null || ! hash_equals($key, $opened)) {
            throw new LogicException('A seal of the vault key did not open again. Nothing was changed.');
        }
    }

    /**
     * The passphrase's rows, locked for this change, if they are still those the keys were opened from.
     *
     * @return Collection<int, VaultKey>
     */
    private function rowsAsTheyWere(?string $mark): Collection
    {
        $rows = VaultKey::query()->where('wrapping', VaultCrypto::PASSPHRASE_WRAPPING)->orderBy('id')->lockForUpdate()->get();

        if ($mark === null || $mark !== $this->keys->passphraseMark()) {
            throw new KeepException('The passphrase was changed in the meantime, so nothing was done. Look at the page again.');
        }

        return $rows;
    }

    /** @return string the passphrase's mark */
    private function requireUnlocked(): string
    {
        $mark = $this->keys->passphraseMark() ?? throw new KeepException('The documents passphrase is off.');
        $this->vault->requireUnlocked();

        return $mark;
    }

    private function unlocked(VaultKey $row): string
    {
        return $this->keys->open($row) ?? throw new VaultLocked;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function changingKeys(Closure $work): mixed
    {
        try {
            return VaultKeys::whileNoOneElseChangesThem($work);
        } catch (VaultException $e) {
            throw new KeepException($e->getMessage());
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function whileNoBackupRuns(Closure $work): mixed
    {
        try {
            $this->backups->prepare();
        } catch (BackupException) {
            // Nowhere to make a backup in, so none is running.
            return $work();
        }

        try {
            return FileLock::run($this->backups->lockPath(), 5, $work, static fn () => throw new KeepException('A backup is being made or restored right now. Wait for it to finish, then try again.'));
        } catch (VaultException) {
            return $work();
        }
    }

    /** @param  array<string, mixed>  $values */
    private static function json(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

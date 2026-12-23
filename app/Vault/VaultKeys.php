<?php

namespace App\Vault;

use Anvil\Core\Clock;
use Anvil\Platform\DataDirectory;
use App\Models\VaultKey;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * The vault key (Keep 0.6, plan section B, Z7): made the first time a file is
 * stored, kept sealed under this install's wrapping key (VaultCrypto), opened
 * when a file is stored or opened, and kept open in memory for the rest of
 * the request only.
 *
 * An install normally has one. A second is made only when none of those in
 * the table opens with this install's key (a database restored or imported
 * without its key, Z9): new files are then stored under the new key, and the
 * old files stay as they are, unreadable here, until the backup they came
 * with is restored or they are removed.
 *
 * With the documents passphrase on (Keep 0.7), the vault key opens only in a
 * request of a session that unlocked the vault: App\Vault\VaultUnlock hands
 * it over then, and takes it back before anyone else's request. Until it has,
 * new files are sealed to the vault's public half.
 */
final class VaultKeys
{
    /** @var array<string, string|null> "id|install key fingerprint" => the vault key, or null when it doesn't open */
    private array $opened = [];

    /** @var array<int, string> id => the vault key, in an unlocked session's request with the passphrase on */
    private array $unlocked = [];

    /** Held while a vault key is made or changes its wraps, so that no key is made beside a passphrase being turned on. */
    public const LOCK_FILE = 'vault-keys.lock';

    /**
     * The key new files are stored under: the newest that opens here, made
     * now if none does. With the passphrase on it is the passphrase's, and
     * null in place of the key itself while the vault is locked: the file is
     * then sealed to the row's public half.
     *
     * @return array{0: VaultKey, 1: string|null}
     *
     * @throws VaultException there is no application key
     */
    public function forStoring(): array
    {
        return $this->ready() ?? self::whileNoOneElseChangesThem(fn (): array => $this->ready() ?? $this->make());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws VaultException
     */
    public static function whileNoOneElseChangesThem(Closure $work): mixed
    {
        return FileLock::run(DataDirectory::path(self::LOCK_FILE), 10, $work, static fn () => throw new VaultException('The vault\'s key is being changed right now. Try again in a few seconds.'));
    }

    /** @return array{0: VaultKey, 1: string|null}|null */
    private function ready(): ?array
    {
        $rows = VaultKey::query()->orderByDesc('id')->get();
        $row = $rows->first(static fn (VaultKey $r): bool => $r->hasPassphrase());

        if ($row !== null) {
            return [$row, $this->open($row)];
        }

        foreach ($rows as $row) {
            $key = $this->open($row);

            if ($key !== null) {
                return [$row, $key];
            }
        }

        return null;
    }

    /** @return array{0: VaultKey, 1: string} */
    private function make(): array
    {
        $key = VaultCrypto::newKey();
        $now = Clock::utc();
        $row = VaultKey::query()->create([
            'wrapped_key' => VaultCrypto::sealVaultKey($key, $this->installKey()),
            'wrapping' => VaultCrypto::WRAPPING,
            'parameters' => json_encode(VaultCrypto::PARAMETERS, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->opened[$this->slot($row->id)] = $key;

        return [$row, $key];
    }

    /**
     * The vault key a row seals, or null when it doesn't open with this
     * install's key or, with the passphrase on, while the vault is locked.
     */
    public function open(VaultKey|int $row): ?string
    {
        $id = $row instanceof VaultKey ? $row->id : $row;

        if (isset($this->unlocked[$id])) {
            return $this->unlocked[$id];
        }

        try {
            $slot = $this->slot($id);
        } catch (VaultException) {
            return null;
        }

        if (array_key_exists($slot, $this->opened)) {
            return $this->opened[$slot];
        }

        $row = $row instanceof VaultKey ? $row : VaultKey::query()->find($id);

        if ($row?->hasPassphrase() === true) {
            return null;
        }

        if ($row === null || $row->wrapping !== VaultCrypto::WRAPPING) {
            return $this->opened[$slot] = null;
        }

        return $this->opened[$slot] = VaultCrypto::openVaultKey($row->wrapped_key, $this->installKey());
    }

    /**
     * The rows the passphrase opens; none with the passphrase off.
     *
     * @return Collection<int, VaultKey>
     */
    public function behindThePassphrase(): Collection
    {
        return VaultKey::query()->where('wrapping', VaultCrypto::PASSPHRASE_WRAPPING)->orderBy('id')->get();
    }

    /** Whether the files under this key open only after an unlock, which this request's session has not made. */
    public function waitsForUnlock(int $id): bool
    {
        return ! isset($this->unlocked[$id]) && VaultKey::query()->whereKey($id)->where('wrapping', VaultCrypto::PASSPHRASE_WRAPPING)->exists();
    }

    /**
     * What an unlock was made with: it changes with the passphrase, and is
     * null once the passphrase is off. An unlock that names another is over.
     */
    public function passphraseMark(): ?string
    {
        $rows = $this->behindThePassphrase();

        return $rows->isEmpty() ? null : hash('sha256', $rows->map(static fn (VaultKey $r): string => $r->id.'|'.$r->wrapped_key)->implode("\n"));
    }

    /**
     * The vault keys for the rest of this request, from an unlocked session.
     *
     * @param  array<int, string>  $keys  by id
     */
    public function unlockWith(#[\SensitiveParameter] array $keys): void
    {
        $this->lockAgain();
        $this->unlocked = $keys;
    }

    /** Whether this request's session has the vault unlocked. False with the passphrase off, when nothing is locked. */
    public function areUnlocked(): bool
    {
        return $this->unlocked !== [];
    }

    /** Forget the keys an unlocked session gave. */
    public function lockAgain(): void
    {
        foreach (array_keys($this->unlocked) as $id) {
            sodium_memzero($this->unlocked[$id]);
        }

        $this->unlocked = [];
    }

    /** Whether some vault key of the table doesn't open here (its files can't be opened). One that waits for the passphrase is not such a key. */
    public function anyLocked(): bool
    {
        foreach (VaultKey::query()->where('wrapping', '<>', VaultCrypto::PASSPHRASE_WRAPPING)->pluck('id') as $id) {
            if ($this->open((int) $id) === null) {
                return true;
            }
        }

        return false;
    }

    /** Forget the keys opened so far (after a restore, or when the application key changes). */
    public function forget(): void
    {
        foreach ($this->opened as $slot => $key) {
            if (is_string($key)) {
                sodium_memzero($this->opened[$slot]);
            }
        }

        $this->opened = [];
        $this->lockAgain();
    }

    /** @throws VaultException */
    public function installKey(): string
    {
        return VaultCrypto::installKey((string) config('app.key'));
    }

    /** @throws VaultException */
    private function slot(int $id): string
    {
        return $id.'|'.hash('sha256', $this->installKey());
    }
}

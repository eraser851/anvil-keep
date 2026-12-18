<?php

namespace App\Vault;

use Anvil\Core\Clock;
use App\Models\VaultKey;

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
 */
final class VaultKeys
{
    /** @var array<string, string|null> "id|install key fingerprint" => the vault key, or null when it doesn't open */
    private array $opened = [];

    /**
     * The key new files are stored under: the newest that opens here, made
     * now if none does.
     *
     * @return array{0: VaultKey, 1: string}
     *
     * @throws VaultException there is no application key
     */
    public function forStoring(): array
    {
        foreach (VaultKey::query()->orderByDesc('id')->get() as $row) {
            $key = $this->open($row);

            if ($key !== null) {
                return [$row, $key];
            }
        }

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
     * install's key.
     */
    public function open(VaultKey|int $row): ?string
    {
        $id = $row instanceof VaultKey ? $row->id : $row;

        try {
            $slot = $this->slot($id);
        } catch (VaultException) {
            return null;
        }

        if (array_key_exists($slot, $this->opened)) {
            return $this->opened[$slot];
        }

        $row = $row instanceof VaultKey ? $row : VaultKey::query()->find($id);

        if ($row === null || $row->wrapping !== VaultCrypto::WRAPPING) {
            return $this->opened[$slot] = null;
        }

        return $this->opened[$slot] = VaultCrypto::openVaultKey($row->wrapped_key, $this->installKey());
    }

    /** Whether some vault key of the table doesn't open here (its files can't be opened). */
    public function anyLocked(): bool
    {
        foreach (VaultKey::query()->pluck('id') as $id) {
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

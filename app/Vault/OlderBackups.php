<?php

namespace App\Vault;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupFile;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Transfer\TransferException;
use App\History\Action;
use App\History\History;
use App\Models\User;
use App\People\RefusedByRole;
use App\Support\KeepException;

/**
 * The backups in the backups folder from before the passphrase was turned on
 * (Keep 0.7, H14). They carry the vault key inside their own encryption, so
 * whoever has one and its backup key opens the documents in it without the
 * passphrase. They are removed only when the owner asks, and only once a
 * backup made since then has been opened, checked in full and found to carry
 * no vault key. Copies kept anywhere else are out of Keep's reach.
 */
final class OlderBackups
{
    public function __construct(
        private readonly VaultKeys $keys,
        private readonly Passphrase $passphrase,
        private readonly BackupStore $store,
        private readonly BackupService $service,
        private readonly KeySource $backupKey,
    ) {}

    /**
     * Newest first; none with the passphrase off. One begun in the very second
     * it was turned on counts as older.
     *
     * @return list<BackupFile>
     */
    public function list(): array
    {
        return $this->split()[0];
    }

    /** The newest backup made with the passphrase on that opens, passes every check and carries no vault key; null when there is none yet. */
    public function checkedSince(): ?BackupFile
    {
        try {
            $secret = $this->backupKey->resolve();
        } catch (BackupException) {
            return null;
        }

        foreach ($this->split()[1] as $file) {
            try {
                if (! in_array('vault_key', $this->service->verify($file->path, $secret)->secrets, true)) {
                    return $file;
                }
            } catch (BackupException|TransferException) {
                // Damaged, or under another backup key: it proves nothing.
            }
        }

        return null;
    }

    /**
     * Remove them all.
     *
     * @return array{removed: list<string>, failed: list<string>} file names
     *
     * @throws RefusedByRole anyone but the owner
     * @throws KeepException no backup made since then could be checked: nothing is removed
     */
    public function remove(User $owner): array
    {
        $this->passphrase->requireOwner($owner);
        $result = ['removed' => [], 'failed' => []];
        $older = $this->list();

        if ($older === []) {
            return $result;
        }

        if ($this->checkedSince() === null) {
            throw new KeepException('No backup made since the passphrase was turned on could be opened and checked, so the older ones were kept. Make a backup first.');
        }

        foreach ($older as $file) {
            $result[@unlink($file->path) ? 'removed' : 'failed'][] = $file->name;
        }

        if ($result['removed'] !== []) {
            History::record(Action::VAULT_OLD_BACKUPS_REMOVED, 'vault', null, null, ['removed' => count($result['removed'])], ['user_id' => $owner->id]);
        }

        return $result;
    }

    /** @return array{0: list<BackupFile>, 1: list<BackupFile>} from before the passphrase, and since */
    private function split(): array
    {
        $since = $this->keys->behindThePassphrase()->max('passphrase_on_at');
        $older = [];
        $newer = [];

        if ($since !== null) {
            foreach ($this->store->list() as $file) {
                $file->time->getTimestamp() <= $since->getTimestamp() ? $older[] = $file : $newer[] = $file;
            }
        }

        return [$older, $newer];
    }
}

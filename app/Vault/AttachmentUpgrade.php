<?php

namespace App\Vault;

use Anvil\Platform\Files\FileStore;
use App\Attachments\AttachmentService;
use App\History\Action;
use App\History\History;
use App\Models\Attachment;
use App\Models\StoredFile;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The upgrade that brings Keep 0.4's attachments into the vault (Keep 0.6,
 * plan section B, Z7, and the Risks section): each plain file in the
 * "attachments" store is encrypted into the vault, the encrypted copy is
 * decrypted again and compared with the plain file's SHA-256, the rows that
 * use it are pointed at it, and only then, once that is saved, is the plain
 * file removed.
 *
 * One file at a time, each step safe to stop after, so an upgrade stopped
 * halfway (a power cut, a closed laptop) carries on where it was at its next
 * run, and no file is ever lost:
 *
 *  - stopped before a file's rows are saved: the plain file is still there and
 *    still used, and the next run encrypts it again (an encrypted copy left
 *    behind with no row is swept after an hour, Vault::sweepOrphans());
 *  - stopped after the rows are saved but before the plain file is removed:
 *    the next run checks the encrypted copy opens to the same SHA-256 and
 *    removes the plain file then.
 *
 * It runs after "php artisan migrate" (so as the first run of 0.6, in the
 * updater, which makes a backup first), from "php artisan keep:vault:upgrade",
 * and from the scheduler while anything is left. Each run that encrypted
 * something leaves one line in the history.
 *
 * With the documents passphrase on (Keep 0.7) and the vault locked, as it is
 * for the scheduler, files are encrypted all the same, their keys sealed to
 * the vault's public half. An encrypted copy from a stopped run can't be
 * opened then to check it, so it is made again from the plain file.
 */
final class AttachmentUpgrade
{
    /** The lock that keeps two runs apart. */
    private const LOCK = 'keep-vault-attachment-upgrade';

    public function __construct(private readonly Vault $vault) {}

    /** Whether this install has the vault's tables yet (not before 0.6's migrations). */
    public static function ready(): bool
    {
        try {
            return Schema::hasTable('stored_files') && Schema::hasColumn('attachments', 'stored_file_id');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * What is left: the plain files attachments still use, and plain files
     * still in the attachments store (used by none, or kept because a run
     * stopped before removing them).
     *
     * @return array{files: int, attachments: int, plain_left: int}
     */
    public function pending(): array
    {
        if (! self::ready()) {
            return ['files' => 0, 'attachments' => 0, 'plain_left' => 0];
        }

        return [
            'files' => (int) Attachment::query()->whereNull('stored_file_id')->distinct()->count('sha256'),
            'attachments' => (int) Attachment::query()->whereNull('stored_file_id')->count(),
            'plain_left' => count(AttachmentService::store()->hashes()),
        ];
    }

    /**
     * Encrypt what is left, at most $limit files this run.
     *
     * @param  (Closure(string, string): void)|null  $step  called after each step with the plain file's SHA-256 and "encrypted" or "removed" (the tests stop a run there)
     * @return array{encrypted: int, removed: int, missing: int, failed: int, busy: bool}
     */
    public function run(?int $limit = null, ?Closure $step = null): array
    {
        $result = ['encrypted' => 0, 'removed' => 0, 'missing' => 0, 'failed' => 0, 'busy' => false];

        if (! self::ready()) {
            return $result;
        }

        $lock = Cache::lock(self::LOCK, 3600);

        if (! $lock->get()) {
            return ['busy' => true] + $result;
        }

        try {
            $plain = AttachmentService::store();

            // 1. Plain files left by a run that stopped after saving the rows: checked, then removed.
            $this->removeEncryptedPlainFiles($plain, $result, $step);

            // 2. Every plain file an attachment still uses.
            $hashes = Attachment::query()->whereNull('stored_file_id')->distinct()->orderBy('sha256')->pluck('sha256');

            foreach ($hashes as $hash) {
                if ($limit !== null && $limit <= $result['encrypted'] + $result['missing'] + $result['failed']) {
                    break;
                }

                $this->encryptOne($plain, (string) $hash, $result, $step);
            }

            // 3. Plain files no attachment uses any more are not kept in the clear either.
            if ($limit === null || $result['encrypted'] < $limit) {
                $this->removeEncryptedPlainFiles($plain, $result, $step);
            }

            $this->vault->sweepOrphans();
        } finally {
            $lock->release();
        }

        if ($result['encrypted'] > 0 || $result['removed'] > 0) {
            History::record(Action::VAULT_ATTACHMENTS_ENCRYPTED, 'vault', null, null, [
                'encrypted' => $result['encrypted'],
                'removed' => $result['removed'],
                'missing' => $result['missing'],
                'left' => $this->pending()['files'],
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, int|bool>  $result
     * @param  (Closure(string, string): void)|null  $step
     */
    private function encryptOne(FileStore $plain, string $hash, array &$result, ?Closure $step): void
    {
        if (! FileStore::isHash($hash) || ! $plain->matches($hash)) {
            // Missing or damaged in the data folder before the upgrade: the attachment says so, as in 0.4.
            $result['missing']++;
            Log::warning('An attachment file was missing or damaged, so it was not encrypted.', ['event' => 'vault.upgrade_missing']);

            return;
        }

        $stream = @fopen($plain->path($hash), 'rb');

        if ($stream === false) {
            $result['failed']++;

            return;
        }

        try {
            $stored = $this->vault->putStream($stream, $hash);
        } catch (VaultException $e) {
            $result['failed']++;
            Log::error('An attachment file could not be encrypted.', ['event' => 'vault.upgrade_failed', 'reason' => $e->getMessage()]);

            return;
        } finally {
            fclose($stream);
        }

        DB::transaction(static function () use ($hash, $stored): void {
            Attachment::query()->whereNull('stored_file_id')->where('sha256', $hash)->update(['stored_file_id' => $stored->id]);
        });

        $result['encrypted']++;

        if ($step !== null) {
            $step($hash, 'encrypted');
        }

        if (! Attachment::query()->whereNull('stored_file_id')->where('sha256', $hash)->exists() && $plain->delete($hash)) {
            $result['removed']++;

            if ($step !== null) {
                $step($hash, 'removed');
            }
        }
    }

    /**
     * Remove the plain files in the attachments store that no attachment
     * needs in the clear: each one whose encrypted copy opens to the same
     * SHA-256 (it is checked first), and each one no row uses at all.
     *
     * @param  array<string, int|bool>  $result
     * @param  (Closure(string, string): void)|null  $step
     */
    private function removeEncryptedPlainFiles(FileStore $plain, array &$result, ?Closure $step): void
    {
        foreach ($plain->hashes() as $hash) {
            if (Attachment::query()->whereNull('stored_file_id')->where('sha256', $hash)->exists()) {
                continue;
            }

            $stored = StoredFile::query()->where('plain_sha256', $hash)->first();

            if ($stored === null && Attachment::query()->where('sha256', $hash)->exists()) {
                continue;
            }

            if ($stored !== null && ! $this->hasGoodCopy($plain, $hash, $stored)) {
                // Its encrypted copy can't be checked here: keep the plain one rather than lose the file.
                continue;
            }

            if ($plain->delete($hash)) {
                $result['removed']++;

                if ($step !== null) {
                    $step($hash, 'removed');
                }
            }
        }
    }

    /** Whether the encrypted copy of a plain file opens to the same SHA-256; while the vault is locked it is stored again, which checks the new copy. */
    private function hasGoodCopy(FileStore $plain, string $hash, StoredFile $stored): bool
    {
        if (! $this->vault->isLocked($stored)) {
            return $this->vault->opens($stored);
        }

        $stream = @fopen($plain->path($hash), 'rb');

        if ($stream === false) {
            return false;
        }

        try {
            $this->vault->putStream($stream, $hash, again: true);

            return true;
        } catch (VaultException) {
            return false;
        } finally {
            fclose($stream);
        }
    }
}

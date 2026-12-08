<?php

namespace App\Attachments;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use Anvil\Platform\StorageException;
use App\History\Action;
use App\History\History;
use App\Models\Attachment;
use App\Models\Transaction;
use App\Support\KeepException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Files kept with a transaction, such as a receipt (Keep 0.4, plan decision
 * X15; mockups XM34 to XM37).
 *
 *  - PDF, JPEG, PNG or WebP, read from the file's own bytes (AttachmentType);
 *    the name's extension must agree. At most 10 MB each and 10 per transaction.
 *  - Pictures are drawn again (CleanImage), which drops hidden data such as a
 *    phone photo's GPS position. A PDF is kept as it is.
 *  - The bytes go in the data folder's "attachments" store (registered in
 *    config/anvil.php, so exports and backups carry them), named by their
 *    SHA-256, so a file attached twice is stored once. Nothing is under public/.
 *  - A stored file that no row uses any more is deleted, once the change that
 *    stopped using it is saved (forgetUnused()): removing one, deleting its
 *    transaction, undoing an import, removing the sample household.
 *  - Every add and remove is in the transaction's history.
 */
final class AttachmentService
{
    /** The store's name in config/anvil.php (transfer.file_stores). */
    public const STORE = 'attachments';

    /** The largest file taken: 10 MB. */
    public const MAX_BYTES = 10485760;

    /** The most files one transaction holds. */
    public const MAX_PER_TRANSACTION = 10;

    /** The longest name kept, in characters. */
    private const MAX_NAME = 255;

    public static function store(): FileStore
    {
        $store = FileStores::find(self::STORE);

        if ($store === null) {
            throw new LogicException('The attachments store is not registered in config/anvil.php (transfer.file_stores).');
        }

        return $store;
    }

    /**
     * Attach a file to a transaction.
     *
     * @param  string  $name  the name the file came with (from the browser: never trusted for its type)
     *
     * @throws KeepException the file is refused, with the reason
     */
    public function add(Transaction $transaction, string $name, string $bytes): Attachment
    {
        $name = self::cleanName($name);

        if ($bytes === '') {
            throw new KeepException($name.' is empty. Nothing was added.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new KeepException($name.' is '.BackupFormat::size(strlen($bytes)).'. The most for one file is 10 MB. Nothing was added.');
        }

        $count = $transaction->attachments()->count();

        if ($count >= self::MAX_PER_TRANSACTION) {
            throw new KeepException('This transaction already has '.$count.' files. That is the most one transaction can hold. Remove one to add another.');
        }

        $type = AttachmentType::sniff($bytes);
        $said = AttachmentType::fromName($name);

        if ($type === null) {
            throw new KeepException(($said !== null ? $name.' isn\'t '.AttachmentType::withArticle($said).'. Its contents are '.AttachmentType::describe($bytes).', whatever its name says.' : $name.' is '.AttachmentType::describe($bytes).'.').' Keep takes PDF, JPEG, PNG or WebP files. Nothing was added.');
        }

        if ($said === null && AttachmentType::hasExtension($name)) {
            throw new KeepException($name.'\'s name says it is a kind of file Keep doesn\'t take, but its contents are '.AttachmentType::withArticle($type).'. Rename it to end in .'.AttachmentType::extension($type).' if that is what it is. Nothing was added.');
        }

        if ($said !== null && $said !== $type) {
            throw new KeepException($name.' isn\'t '.AttachmentType::withArticle($said).'. Its contents are '.AttachmentType::withArticle($type).', whatever its name says. Rename it to end in .'.AttachmentType::extension($type).' if that is what it is. Nothing was added.');
        }

        if ($said === null) {
            $name = self::fitName($name.'.'.AttachmentType::extension($type));
        }

        $stored = AttachmentType::isImage($type) ? CleanImage::reencode($bytes, $type, $name) : $bytes;

        $store = self::store();
        $created = false;

        try {
            $hash = self::putBytes($store, $stored, $created);
        } catch (StorageException $e) {
            throw new KeepException(strlen($stored) > self::MAX_BYTES
                ? $name.' is larger than 10 MB once its picture is drawn again. Nothing was added.'
                : 'The file could not be saved in the data folder: '.$e->getMessage());
        }

        try {
            return DB::transaction(function () use ($transaction, $name, $type, $stored, $hash): Attachment {
                // Counted again inside the change, so two at once can't pass ten.
                $count = $transaction->attachments()->lockForUpdate()->count();

                if ($count >= self::MAX_PER_TRANSACTION) {
                    throw new KeepException('This transaction already has '.$count.' files. That is the most one transaction can hold. Remove one to add another.');
                }

                $same = $transaction->attachments()->where('sha256', $hash)->value('original_name');

                if ($same !== null) {
                    throw new KeepException($name.' is already attached to this transaction'.($same !== $name ? ', as '.$same : '').'. Nothing was added.');
                }

                $attachment = Attachment::query()->create([
                    'transaction_id' => $transaction->id,
                    'original_name' => $name,
                    'media_type' => $type,
                    'size_bytes' => strlen($stored),
                    'sha256' => $hash,
                    'added_by' => auth()->id(),
                ]);

                History::record(Action::ATTACHMENT_ADDED, 'transaction', $transaction->id, null, ['attachment_id' => $attachment->id] + $attachment->snapshot() + ['reencoded' => AttachmentType::isImage($type)], [
                    'account_id' => $transaction->account_id,
                ]);

                return $attachment;
            });
        } catch (Throwable $e) {
            // A file put in the store for this row only goes again when the row was not kept.
            if ($created) {
                $this->forgetUnused([$hash]);
            }

            throw $e;
        }
    }

    /** Remove one file from its transaction. */
    public function remove(Attachment $attachment): void
    {
        DB::transaction(function () use ($attachment): void {
            $transaction = $attachment->transaction;
            $before = ['attachment_id' => $attachment->id] + $attachment->snapshot();
            $attachment->delete();

            History::record(Action::ATTACHMENT_REMOVED, 'transaction', $attachment->transaction_id, $before, null, [
                'account_id' => $transaction?->account_id,
            ]);

            $this->forgetUnused([$attachment->sha256]);
        });
    }

    /**
     * The stored files of these transactions' attachments, before they are
     * deleted with them, for forgetUnused().
     *
     * @param  list<int>  $transactionIds
     * @return list<string>
     */
    public static function hashesOf(array $transactionIds): array
    {
        $hashes = [];

        foreach (array_chunk($transactionIds, 500) as $chunk) {
            foreach (Attachment::query()->whereIn('transaction_id', $chunk)->pluck('sha256') as $hash) {
                $hashes[(string) $hash] = true;
            }
        }

        return array_keys($hashes);
    }

    /**
     * Delete the stored files with these hashes that no attachment uses any
     * more. Inside a database change it waits until the change is saved, so a
     * change that is rolled back never loses a file.
     *
     * @param  list<string>  $hashes
     */
    public function forgetUnused(array $hashes): void
    {
        if ($hashes === []) {
            return;
        }

        DB::afterCommit(static function () use ($hashes): void {
            $store = self::store();

            foreach (array_unique($hashes) as $hash) {
                if (FileStore::isHash($hash) && ! Attachment::query()->where('sha256', $hash)->exists()) {
                    $store->delete($hash);
                }
            }
        });
    }

    /**
     * The name to keep: the last part of what the browser sent (never a
     * folder), without control characters or slashes, at most 255 characters
     * with its extension kept.
     */
    public static function cleanName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', basename($name));
        $name = (string) @iconv('UTF-8', 'UTF-8//IGNORE', $name);
        $name = trim(str_replace(['/', '"'], ['', '\''], $name), " .\t");

        return self::fitName($name === '' ? 'file' : $name);
    }

    private static function fitName(string $name): string
    {
        if (mb_strlen($name) <= self::MAX_NAME) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $extension = $extension === '' || mb_strlen($extension) > 10 ? '' : '.'.$extension;

        return mb_substr(mb_substr($name, 0, mb_strlen($name) - mb_strlen($extension)), 0, self::MAX_NAME - mb_strlen($extension)).$extension;
    }

    /** @throws StorageException */
    private static function putBytes(FileStore $store, string $bytes, bool &$created): string
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new StorageException('A stored file could not be written.');
        }

        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $isNew = null;
            $hash = $store->putStream($stream, null, $isNew);
            $created = (bool) $isNew;

            return $hash;
        } finally {
            fclose($stream);
        }
    }
}

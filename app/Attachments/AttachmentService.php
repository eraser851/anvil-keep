<?php

namespace App\Attachments;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use App\History\Action;
use App\History\History;
use App\Models\Attachment;
use App\Models\StoredFile;
use App\Models\Transaction;
use App\Support\KeepException;
use App\Support\Saving;
use App\Vault\Vault;
use App\Vault\VaultException;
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
 *  - From Keep 0.6 the bytes are encrypted into the vault (App\Vault\Vault,
 *    plan section B, Z7), a file attached twice stored once; the row keeps
 *    the plain file's SHA-256 and points at its stored file. Files attached
 *    before 0.6 sat in the "attachments" store in the clear, named by their
 *    SHA-256; App\Vault\AttachmentUpgrade encrypts them, and until it has, they
 *    open from there as before. Nothing is under public/.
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

    public function __construct(private readonly Vault $vault) {}

    /** The store of the files attached before Keep 0.6, in the clear until the upgrade has encrypted them. */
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

        if (strlen($stored) > self::MAX_BYTES) {
            throw new KeepException($name.' is larger than 10 MB once its picture is drawn again. Nothing was added.');
        }

        $hash = hash('sha256', $stored);

        try {
            $file = $this->vault->put($stored);
        } catch (VaultException $e) {
            throw new KeepException('The file could not be saved in the data folder: '.$e->getMessage());
        }

        try {
            return DB::transaction(function () use ($transaction, $name, $type, $stored, $hash, $file): Attachment {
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
                    'stored_file_id' => $file->id,
                    'added_by' => auth()->id(),
                ]);

                History::record(Action::ATTACHMENT_ADDED, 'transaction', $transaction->id, null, ['attachment_id' => $attachment->id] + $attachment->snapshot() + ['reencoded' => AttachmentType::isImage($type)], [
                    'account_id' => $transaction->account_id,
                ]);

                return $attachment;
            });
        } catch (Throwable $e) {
            // A stored file no row uses goes again.
            $this->forgetUnused([$hash]);

            throw $e;
        }
    }

    /** Remove one file from its transaction. */
    public function remove(Attachment $attachment): void
    {
        Saving::run(function () use ($attachment): void {
            $transaction = $attachment->refresh()->transaction;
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
     * Delete the files with these (plain) hashes that no attachment uses any
     * more: a plain file from before 0.6 that no attachment uses, and an
     * encrypted one that no attachment and no tax document uses. Inside a
     * database change it waits until the change is saved, so a change that is
     * rolled back never loses a file.
     *
     * @param  list<string>  $hashes
     */
    public function forgetUnused(array $hashes): void
    {
        if ($hashes === []) {
            return;
        }

        $vault = $this->vault;

        DB::afterCommit(static function () use ($hashes, $vault): void {
            $store = self::store();
            $stored = [];

            foreach (array_unique($hashes) as $hash) {
                if (! FileStore::isHash($hash)) {
                    continue;
                }

                if (! Attachment::query()->where('sha256', $hash)->whereNull('stored_file_id')->exists()) {
                    $store->delete($hash);
                }

                $id = StoredFile::query()->where('plain_sha256', $hash)->value('id');

                if ($id !== null) {
                    $stored[] = (int) $id;
                }
            }

            $vault->forgetUnused($stored);
        });
    }

    /**
     * Check that an attachment's file opens: decrypted from the vault and
     * compared with its SHA-256, or, for a file the upgrade has not encrypted
     * yet, compared in the attachments store. Nothing is kept.
     *
     * @throws VaultException missing, damaged, or not openable with this install's key
     */
    public function check(Attachment $attachment): void
    {
        $file = $this->storedFile($attachment);

        if ($file !== null) {
            $this->vault->check($file);

            return;
        }

        $store = self::store();

        if (! $store->has($attachment->sha256)) {
            throw new VaultException('missing');
        }

        if (! $store->matches($attachment->sha256)) {
            throw new VaultException('damaged');
        }
    }

    /**
     * Hand an attachment's bytes to $sink, chunk by chunk, after check().
     *
     * @param  callable(string): void  $sink
     *
     * @throws VaultException
     */
    public function stream(Attachment $attachment, callable $sink): void
    {
        $file = $this->storedFile($attachment);

        if ($file !== null) {
            $this->vault->stream($file, $sink);

            return;
        }

        $in = @fopen(self::store()->path($attachment->sha256), 'rb');

        if ($in === false) {
            throw new VaultException('could not be read');
        }

        try {
            while (! feof($in)) {
                $chunk = fread($in, 65536);

                if ($chunk === false) {
                    throw new VaultException('could not be read');
                }

                if ($chunk !== '') {
                    $sink($chunk);
                }
            }
        } finally {
            fclose($in);
        }
    }

    /** @throws VaultException */
    private function storedFile(Attachment $attachment): ?StoredFile
    {
        if ($attachment->stored_file_id === null) {
            return null;
        }

        return StoredFile::query()->find($attachment->stored_file_id) ?? throw new VaultException('missing');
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
}

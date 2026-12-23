<?php

namespace App\Vault;

use App\Attachments\AttachmentService;
use App\History\Action;
use App\History\History;
use App\Models\Attachment;
use App\Models\HistoryEntry;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\Transaction;
use App\Support\Show;

/**
 * Which stored files can't be opened, and what uses each (Keep 0.6, the
 * damaged-document mark): the tax documents and the attachments whose file
 * is missing from the data folder, no longer matches its name (the SHA-256
 * of its encrypted bytes), or doesn't open with this install's key.
 *
 * Two checks, so that no page decrypts or hashes every file each time it is
 * shown:
 *
 *  - quick(), on every view of Taxes › Documents: is each file there, at the
 *    size recorded when it was stored? Only a stat per file. It finds a file
 *    that is missing or cut short or grown, not one with a byte changed in
 *    place.
 *  - check(), from "Check the files" on Taxes › Documents: hashes every stored file against its name and opens
 *    each that matches, as a backup would hash it and as "Open" would open
 *    it; then records what it found in the history (Action::VAULT_FILES_CHECKED),
 *    with each problem's stored file and its name then. No column is needed:
 *    the latest check is read back from the history, and a problem counts only
 *    while that stored file still has the same name (a file added again
 *    replaces it).
 *
 * Only a file that no longer matches its name stops a backup or an export
 * (the shared platform hashes every stored file into them and refuses a
 * mismatch). A missing file, or one that matches but doesn't open here, is
 * carried as it is.
 */
final class FileProblems
{
    public const MISSING = 'missing';

    public const DAMAGED = 'damaged';

    public const CANT_OPEN = 'cant_open';

    /** What each problem is, in the words the pages use. */
    public const SAYS = [
        self::MISSING => 'Its file is missing from the data folder.',
        self::DAMAGED => 'Its file no longer matches its checksum, so it is damaged. Backups and exports stop until it is removed or its file is added again.',
        self::CANT_OPEN => VaultException::CANT_OPEN,
    ];

    public function __construct(private readonly Vault $vault) {}

    /**
     * The quick check of some stored files: a stat each.
     *
     * @param  iterable<StoredFile>  $files
     * @return array<int, string> stored file id => problem
     */
    public function quick(iterable $files): array
    {
        $problems = [];
        $store = Vault::store();

        foreach ($files as $file) {
            if (! $store->has($file->encrypted_sha256)) {
                $problems[$file->id] = self::MISSING;

                continue;
            }

            $size = @filesize($store->path($file->encrypted_sha256));

            if ($size === false || $size !== (int) $file->encrypted_bytes) {
                $problems[$file->id] = self::DAMAGED;
            }
        }

        return $problems;
    }

    /**
     * The full check of every stored file and every attachment still in the
     * clear, recorded in the history.
     *
     * @return array{checked: int, problems: list<array{store: string, hash: string, stored_file_id: ?int, problem: string}>}
     *
     * @throws VaultLocked with the documents passphrase on (Keep 0.7): nothing is checked, and nothing recorded
     */
    public function check(): array
    {
        $this->vault->requireUnlocked();
        $problems = [];
        $checked = 0;
        $store = Vault::store();

        foreach (StoredFile::query()->orderBy('id')->cursor() as $file) {
            $checked++;
            $problem = null;

            if (! $store->has($file->encrypted_sha256)) {
                $problem = self::MISSING;
            } elseif (! $store->matches($file->encrypted_sha256)) {
                $problem = self::DAMAGED;
            } elseif (! $this->vault->opens($file)) {
                $problem = self::CANT_OPEN;
            }

            if ($problem !== null) {
                $problems[] = ['store' => 'vault', 'hash' => $file->encrypted_sha256, 'stored_file_id' => $file->id, 'problem' => $problem];
            }
        }

        // Attachments from Keep 0.4 the upgrade hasn't encrypted yet: their plain file, by its SHA-256.
        $plain = AttachmentService::store();
        foreach (Attachment::query()->whereNull('stored_file_id')->distinct()->orderBy('sha256')->pluck('sha256') as $hash) {
            $checked++;
            $problem = ! $plain->has($hash) ? self::MISSING : (! $plain->matches($hash) ? self::DAMAGED : null);

            if ($problem !== null) {
                $problems[] = ['store' => 'attachments', 'hash' => $hash, 'stored_file_id' => null, 'problem' => $problem];
            }
        }

        History::record(Action::VAULT_FILES_CHECKED, 'vault', null, null, ['checked' => $checked, 'problems' => $problems]);

        return ['checked' => $checked, 'problems' => $problems];
    }

    /** The latest full check, or null when none was made. */
    public function lastCheck(): ?HistoryEntry
    {
        return HistoryEntry::query()->where('action', Action::VAULT_FILES_CHECKED)->latest('id')->first();
    }

    /**
     * Every problem known now: the latest full check's that still apply (the
     * file has the same name and, for "missing", is still missing), and the
     * quick check's of every stored file in use.
     *
     * @return array<string, string> "store|hash" => problem
     */
    public function known(): array
    {
        $known = [];
        $last = $this->lastCheck();

        foreach ((array) ($last?->new_values['problems'] ?? []) as $p) {
            $store = (string) ($p['store'] ?? '');
            $hash = (string) ($p['hash'] ?? '');

            if ($store === 'vault') {
                $file = StoredFile::query()->find((int) ($p['stored_file_id'] ?? 0));

                // Replaced (a file added again) or deleted since: no longer a problem.
                if ($file === null || ! hash_equals($file->encrypted_sha256, $hash)) {
                    continue;
                }

                // Put back since: the check of that moment no longer holds for "missing".
                if ($p['problem'] === self::MISSING && Vault::store()->has($hash)) {
                    continue;
                }
            } elseif ($store === 'attachments') {
                if (! Attachment::query()->whereNull('stored_file_id')->where('sha256', $hash)->exists()) {
                    continue;
                }

                if ($p['problem'] === self::MISSING && AttachmentService::store()->has($hash)) {
                    continue;
                }
            } else {
                continue;
            }

            $known[$store.'|'.$hash] = (string) $p['problem'];
        }

        $used = StoredFile::query()
            ->where(fn ($q) => $q->whereIn('id', TaxDocument::query()->whereNotNull('stored_file_id')->select('stored_file_id'))
                ->orWhereIn('id', Attachment::query()->whereNotNull('stored_file_id')->select('stored_file_id')))
            ->get()->keyBy('id');

        foreach ($this->quick($used) as $id => $problem) {
            $known['vault|'.$used[$id]->encrypted_sha256] ??= $problem;
        }

        return $known;
    }

    /**
     * What uses a stored file, for a link to each: the tax documents (kept or
     * removed) and the transactions it is attached to.
     *
     * @return list<array{kind: string, label: string, url: string, document_id: ?int}>
     */
    public function users(string $store, string $hash): array
    {
        $users = [];

        if ($store === 'vault') {
            $file = StoredFile::query()->where('encrypted_sha256', $hash)->first();

            if ($file === null) {
                return [];
            }

            foreach (TaxDocument::query()->where('stored_file_id', $file->id)->orderBy('id')->get() as $document) {
                $users[] = ['kind' => 'document', 'label' => $document->title.' ('.$document->tax_year.' document'.($document->removed_at !== null ? ', removed' : '').')', 'url' => route('taxes.documents.show', $document), 'document_id' => $document->id];
            }

            $attachments = Attachment::query()->where('stored_file_id', $file->id);
        } elseif ($store === 'attachments') {
            $attachments = Attachment::query()->whereNull('stored_file_id')->where('sha256', $hash);
        } else {
            return [];
        }

        foreach ($attachments->orderBy('id')->get() as $attachment) {
            $transaction = Transaction::query()->find($attachment->transaction_id);

            if ($transaction === null) {
                continue;
            }

            $users[] = [
                'kind' => 'attachment',
                'label' => $attachment->original_name.', attached to '.Show::shortDay($transaction->date).', '.($transaction->payee ?? 'a transaction').', '.$transaction->amount()->format(),
                'url' => route('transactions.edit', $transaction).'#files',
                'document_id' => null,
            ];
        }

        return $users;
    }

    /**
     * Every known problem with what it belongs to, documents first.
     *
     * @return list<array{problem: string, says: string, kind: string, label: string, url: string, document_id: ?int}>
     */
    public function listed(): array
    {
        $rows = [];

        foreach ($this->known() as $key => $problem) {
            [$store, $hash] = explode('|', $key, 2);

            foreach ($this->users($store, $hash) as $user) {
                $rows[] = ['problem' => $problem, 'says' => self::SAYS[$problem]] + $user;
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['kind'] === 'document' ? 0 : 1, $a['label']] <=> [$b['kind'] === 'document' ? 0 : 1, $b['label']]);

        return $rows;
    }
}

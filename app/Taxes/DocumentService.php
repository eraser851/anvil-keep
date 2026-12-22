<?php

namespace App\Taxes;

use Anvil\Core\Clock;
use App\Attachments\AttachmentService;
use App\Attachments\AttachmentType;
use App\Attachments\CleanImage;
use App\History\Action;
use App\History\History;
use App\Models\TaxDocument;
use App\Models\TaxDocumentLink;
use App\Models\TaxManualItem;
use App\Models\TaxPayment;
use App\Models\TaxTag;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Support\KeepException;
use App\Support\Saving;
use App\Vault\Vault;
use App\Vault\VaultException;
use Illuminate\Support\Collection;

/**
 * The vault's documents (Keep 0.6, plan section B, Z7 and Z8; mockups
 * documents, documents-empty, documents-first, documents-too-large,
 * documents-wrong-type, document-cant-open).
 *
 *  - A file is PDF, JPEG, PNG or WebP, read from its bytes, at most 10 MB;
 *    pictures are drawn again as 0.4's attachments are (CleanImage). It is
 *    encrypted into the vault (App\Vault\Vault) before anything is saved.
 *  - "Copy last year's list" makes last year's documents into rows expected
 *    this year (title, kind and from, no file); adding a file to one ticks it.
 *    Keep never says which documents anyone should have (Z8).
 *  - Removing one moves it to "Removed" for 30 days; then it goes, row,
 *    links and file. "Remove now" does that at once, after a confirm.
 *  - Every change is in the document's history.
 */
final class DocumentService
{
    /** The largest file taken: 10 MB (plan section B, corrected December 16). */
    public const MAX_BYTES = Vault::MAX_PLAIN_BYTES;

    public function __construct(private readonly Vault $vault) {}

    /**
     * Add a document with its file, or add the file to a row copied from last
     * year ($expected). Such a row keeps its own title, kind, sender, year and
     * note; only the day it came is taken from $values, if it has none.
     *
     * @param  array{tax_year: int, title: string, kind: string, from: ?string, received_on: ?string, note?: ?string}  $values
     *
     * @throws FieldRefused
     */
    public function add(array $values, string $fileName, string $bytes, ?TaxDocument $expected = null): TaxDocument
    {
        [$type, $stored, $name] = self::readFile($fileName, $bytes);

        try {
            $file = $this->vault->put($stored);
        } catch (VaultException $e) {
            throw new FieldRefused('The file could not be saved in the data folder: '.$e->getMessage(), 'file');
        }

        try {
            return Saving::run(function () use ($values, $type, $name, $file, $expected): TaxDocument {
                $given = self::fields($values);
                $fields = [
                    'stored_file_id' => $file->id,
                    'original_name' => $name,
                    'media_type' => $type,
                    'expected' => false,
                ];

                if ($expected !== null) {
                    $had = $expected->stored_file_id;
                    $expected->refresh();

                    if ($expected->stored_file_id !== $had) {
                        if ($expected->stored_file_id === $file->id) {
                            return $expected;
                        }

                        throw new FieldRefused('Another file was added to '.$expected->title.' in the meantime, so this one was not. Look at that one first.', 'file');
                    }

                    // Its title, kind and the rest are the row's own, as they are by now.
                    $fields['received_on'] = $expected->received_on ?? $given['received_on'];
                    $before = $expected->snapshot();
                    $expected->forceFill($fields)->save();
                    History::record(Action::TAX_DOCUMENT_ADDED, 'tax_document', $expected->id, $before, $expected->snapshot() + ['size' => $file->plain_bytes]);

                    return $expected;
                }

                $document = TaxDocument::query()->create($given + $fields + ['added_by' => auth()->id()]);
                History::record(Action::TAX_DOCUMENT_ADDED, 'tax_document', $document->id, null, $document->snapshot() + ['size' => $file->plain_bytes]);

                return $document;
            });
        } catch (\Throwable $e) {
            $this->vault->forgetUnused([$file->id]);

            throw $e;
        }
    }

    /**
     * Change a document's title, kind, sender, date, note or tax year.
     *
     * @param  array{tax_year: int, title: string, kind: string, from: ?string, received_on: ?string, note?: ?string}  $values
     */
    public function update(TaxDocument $document, array $values): void
    {
        Saving::run(function () use ($document, $values): void {
            $document->refresh();

            $before = $document->snapshot();
            $document->forceFill(self::fields($values))->save();
            $after = $document->snapshot();

            [$old, $new] = self::changed($before, $after);

            if ($new !== []) {
                History::record(Action::TAX_DOCUMENT_EDITED, 'tax_document', $document->id, $old, $new);
            }
        });
    }

    /**
     * What a document supports: these transactions and tags, in place of
     * those it had. (Payments and gifts not in money point at their document
     * themselves, on their own pages.)
     *
     * @param  list<int>  $transactionIds
     * @param  list<int>  $tagIds
     */
    public function link(TaxDocument $document, array $transactionIds, array $tagIds): void
    {
        Saving::run(function () use ($document, $transactionIds, $tagIds): void {
            $before = $this->linkNames($document);
            $document->links()->delete();
            $now = Clock::utc();

            foreach (array_unique(array_map('intval', $transactionIds)) as $id) {
                if (Transaction::query()->whereKey($id)->exists()) {
                    TaxDocumentLink::query()->create(['tax_document_id' => $document->id, 'transaction_id' => $id, 'created_at' => $now, 'updated_at' => $now]);
                }
            }

            foreach (array_unique(array_map('intval', $tagIds)) as $id) {
                if (TaxTag::query()->whereKey($id)->exists()) {
                    TaxDocumentLink::query()->create(['tax_document_id' => $document->id, 'tax_tag_id' => $id, 'created_at' => $now, 'updated_at' => $now]);
                }
            }

            $after = $this->linkNames($document);

            if ($before !== $after) {
                History::record(Action::TAX_DOCUMENT_EDITED, 'tax_document', $document->id, ['supports' => $before], ['supports' => $after]);
            }
        });
    }

    /**
     * Copy last year's documents as rows expected this year (Z8): title, kind
     * and from, no file. A title already in this year's list is not copied
     * again. Returns how many were made.
     */
    public function copyLastYear(int $year): int
    {
        return Saving::run(function () use ($year): int {
            $have = TaxDocument::query()->kept()->where('tax_year', $year)->pluck('title')->map(fn (string $t): string => mb_strtolower($t))->all();
            $made = 0;

            foreach (TaxDocument::query()->kept()->where('tax_year', $year - 1)->orderBy('id')->get() as $last) {
                if (in_array(mb_strtolower($last->title), $have, true)) {
                    continue;
                }

                TaxDocument::query()->create([
                    'tax_year' => $year,
                    'title' => $last->title,
                    'kind' => $last->kind,
                    'from_name' => $last->from_name,
                    'expected' => true,
                    'added_by' => auth()->id(),
                ]);
                $have[] = mb_strtolower($last->title);
                $made++;
            }

            if ($made > 0) {
                History::record(Action::TAX_DOCUMENTS_COPIED, 'tax_year', $year, null, ['from_year' => $year - 1, 'copied' => $made]);
            }

            return $made;
        });
    }

    /** Move a document to "Removed" for 30 days. Its file is kept until then. */
    public function remove(TaxDocument $document): void
    {
        Saving::run(function () use ($document): void {
            $document->refresh();

            if ($document->removed_at !== null) {
                return;
            }

            $document->forceFill(['removed_at' => Clock::utc()])->save();
            History::record(Action::TAX_DOCUMENT_REMOVED, 'tax_document', $document->id, $document->snapshot(), null);
        });
    }

    /** Bring a document back from "Removed". */
    public function restore(TaxDocument $document): void
    {
        Saving::run(function () use ($document): void {
            $document->refresh();

            if ($document->removed_at === null) {
                return;
            }

            $document->forceFill(['removed_at' => null])->save();
            History::record(Action::TAX_DOCUMENT_RESTORED, 'tax_document', $document->id, null, $document->snapshot());
        });
    }

    /**
     * Delete a document for good: its row, its links, and its file once no
     * attachment or other document uses it. Payments and gifts that pointed
     * at it keep their figures and lose only the link.
     */
    public function delete(TaxDocument $document): void
    {
        Saving::run(function () use ($document): void {
            $document->refresh();

            $file = $document->stored_file_id;
            $before = $document->snapshot();
            TaxPayment::query()->where('tax_document_id', $document->id)->update(['tax_document_id' => null]);
            TaxManualItem::query()->where('tax_document_id', $document->id)->update(['tax_document_id' => null]);
            $document->links()->delete();
            $document->delete();
            History::record(Action::TAX_DOCUMENT_DELETED, 'tax_document', $document->id, $before, null);
            $this->vault->forgetUnused([$file]);
        });
    }

    /** Delete the documents removed more than 30 days ago. Returns how many. */
    public function purgeRemoved(): int
    {
        $before = Clock::utc()->subDays(TaxDocument::KEEP_REMOVED_DAYS);
        $count = 0;

        foreach (TaxDocument::query()->whereNotNull('removed_at')->where('removed_at', '<', $before)->pluck('id') as $id) {
            $count += Saving::run(function () use ($id, $before): int {
                // Looked for again: another page may have deleted it, or brought it back, just before.
                $document = TaxDocument::query()->whereNotNull('removed_at')->where('removed_at', '<', $before)->find($id);

                if ($document === null) {
                    return 0;
                }

                $this->delete($document);

                return 1;
            });
        }

        return $count;
    }

    /**
     * What a document supports, in words, for its row: "the tag Withholding:
     * federal", "the gift not in money of Sep 12 (two bags of clothing)",
     * "the Eastbay Hospice gift charged Jan 2, 2027, moved to 2026".
     *
     * @param  Collection<int, TaxDocument>  $documents
     * @return array<int, list<string>> document id => phrases
     */
    public function supports(Collection $documents): array
    {
        $ids = $documents->pluck('id')->all();
        $out = array_fill_keys($ids, []);

        if ($ids === []) {
            return $out;
        }

        $links = TaxDocumentLink::query()->with(['tag', 'transaction', 'line.transaction'])->whereIn('tax_document_id', $ids)->orderBy('id')->get();

        foreach ($links as $link) {
            if ($link->tag !== null) {
                $out[$link->tax_document_id][] = 'the tag '.$link->tag->name;
            }
        }

        foreach (TaxManualItem::query()->whereIn('tax_document_id', $ids)->orderBy('date')->get() as $gift) {
            $out[$gift->tax_document_id][] = 'the gift not in money of '.$gift->date->format('M j').($gift->description !== null && $gift->description !== '' ? ' ('.mb_strtolower(mb_substr($gift->description, 0, 1)).mb_substr($gift->description, 1).')' : '');
        }

        foreach (TaxPayment::query()->whereIn('tax_document_id', $ids)->orderBy('id')->get() as $payment) {
            $out[$payment->tax_document_id][] = 'the '.($payment->from_statement ? 'figure from a statement' : 'payment').($payment->period !== null && $payment->period !== '' ? ' "'.$payment->period.'"' : '').' to '.$payment->paid_to;
        }

        foreach ($links as $link) {
            $transaction = $link->transaction ?? $link->line?->transaction;

            if ($transaction === null) {
                continue;
            }

            $out[$link->tax_document_id][] = $this->transactionPhrase($transaction);
        }

        return $out;
    }

    /** @return list<string> */
    public function linkNames(TaxDocument $document): array
    {
        return array_values($this->supports(collect([$document]))[$document->id] ?? []);
    }

    /**
     * Check a file and say what is wrong with it, as the mockups do.
     *
     * @return array{0: string, 1: string, 2: string} its type, the bytes to store (a picture drawn again) and its name
     *
     * @throws FieldRefused
     */
    public static function readFile(string $fileName, string $bytes): array
    {
        $name = AttachmentService::cleanName($fileName);

        if ($bytes === '') {
            throw new FieldRefused('This file is empty.', 'file');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new FieldRefused(self::tooLarge(strlen($bytes)), 'file');
        }

        $type = AttachmentType::sniff($bytes);

        if ($type === null) {
            throw new FieldRefused('This file is '.AttachmentType::describe($bytes).'. Keep accepts PDF, JPEG, PNG or WebP.', 'file');
        }

        $said = AttachmentType::fromName($name);

        if ($said !== null && $said !== $type) {
            throw new FieldRefused('This file\'s name says '.AttachmentType::label($said).', but it is '.AttachmentType::withArticle($type).'. Rename it to end in .'.AttachmentType::extension($type).' if that is what it is.', 'file');
        }

        if ($said === null) {
            $name = AttachmentService::cleanName(pathinfo($name, PATHINFO_FILENAME).'.'.AttachmentType::extension($type));
        }

        try {
            $stored = AttachmentType::isImage($type) ? CleanImage::reencode($bytes, $type, $name) : $bytes;
        } catch (KeepException $e) {
            throw new FieldRefused($e->getMessage(), 'file');
        }

        if (strlen($stored) > self::MAX_BYTES) {
            throw new FieldRefused('This picture is larger than 10 MB once it is drawn again. A document can be up to 10 MB.', 'file');
        }

        return [$type, $stored, $name];
    }

    /** "This file is 14.2 MB. A document can be up to 10 MB." */
    public static function tooLarge(int $bytes): string
    {
        // In megabytes to one place, rounded up, so a file just over the limit never reads as "10 MB".
        $tenths = (int) ceil($bytes * 10 / 1048576);

        return 'This file is '.intdiv($tenths, 10).'.'.($tenths % 10).' MB. A document can be up to 10 MB.';
    }

    private function transactionPhrase(Transaction $transaction): string
    {
        $date = $transaction->date;
        $tagLinks = TaxTagLink::query()->with('tag')
            ->where(fn ($q) => $q->where('transaction_id', $transaction->id)->orWhereIn('transaction_split_id', $transaction->splits()->select('id')))
            ->get();
        $countedIn = $tagLinks->pluck('tax_year')->filter()->first();
        $gift = $tagLinks->contains(fn (TaxTagLink $l): bool => $l->tag?->purpose === TagPurpose::Charitable);
        $payee = $transaction->payee !== null && $transaction->payee !== '' ? $transaction->payee.' ' : '';

        return 'the '.$payee.($gift ? 'gift charged ' : 'transaction of ').$date->format('M j, Y')
            .($countedIn !== null && (int) $countedIn !== (int) $date->format('Y') ? ', moved to '.(int) $countedIn : '');
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function fields(array $values): array
    {
        $kind = array_key_exists($values['kind'], TaxDocument::KINDS) ? $values['kind'] : 'other';
        $from = trim((string) ($values['from'] ?? ''));
        $note = trim((string) ($values['note'] ?? ''));

        return [
            'tax_year' => (int) $values['tax_year'],
            'title' => trim($values['title']),
            'kind' => $kind,
            'from_name' => $from === '' ? null : $from,
            'received_on' => ($values['received_on'] ?? '') === '' ? null : $values['received_on'],
            'note' => $note === '' ? null : $note,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function changed(array $before, array $after): array
    {
        $old = [];
        $new = [];

        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $old[$key] = $before[$key] ?? null;
                $new[$key] = $value;
            }
        }

        return [$old, $new];
    }
}

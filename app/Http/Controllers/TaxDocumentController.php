<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\Attachments\AttachmentType;
use App\History\Action;
use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Http\LockedPage;
use App\Models\HistoryEntry;
use App\Models\TaxDocument;
use App\Models\TaxTag;
use App\Models\User;
use App\Support\Show;
use App\Support\ZipStream;
use App\Taxes\DocumentService;
use App\Taxes\DocumentsYear;
use App\Taxes\FieldRefused;
use App\Taxes\TagTotals;
use App\Vault\AttachmentUpgrade;
use App\Vault\FileProblems;
use App\Vault\FileResponse;
use App\Vault\PassphraseCheck;
use App\Vault\Vault;
use App\Vault\VaultException;
use App\Vault\VaultKeys;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule as ValidationRule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Taxes › Documents, the vault (Keep 0.6, plan section B, Z7 and Z8; mockups
 * documents, documents-empty, documents-first, documents-too-large,
 * documents-wrong-type, document-cant-open): a tax year's documents, adding
 * one, its details, opening it (decrypted only as it is sent, after it is
 * checked), what it supports, removing it, "Copy last year's list" and
 * "Download all documents for 2026".
 */
class TaxDocumentController extends Controller
{
    use PicksTaxYear;

    public function __construct(
        private readonly DocumentService $documents,
        private readonly Vault $vault,
    ) {}

    public function index(Request $request, DocumentsYear $year, AttachmentUpgrade $upgrade, VaultKeys $keys, FileProblems $files, PassphraseCheck $check): View
    {
        // Documents removed more than 30 days ago go now, with their files. A viewer's visit deletes nothing (Keep 0.7).
        if (Gate::allows('change-household')) {
            $this->documents->purgeRemoved();
        }

        [$taxYear, $years] = $this->taxYear($request);
        $list = $year->documents($taxYear);
        $removed = TaxDocument::query()->whereNotNull('removed_at')->where('tax_year', $taxYear)->orderByDesc('removed_at')->get();
        $tooLarge = (int) $request->query('too_large', 0);
        // The quick check (a stat per file) and the latest "Check the files"; nothing is decrypted here.
        $problems = $files->listed();
        $marks = [];
        foreach ($problems as $p) {
            if ($p['document_id'] !== null) {
                $marks[$p['document_id']] = $p['problem'];
            }
        }

        // Keep 0.7: with a passphrase on and the vault locked, this page is where it is unlocked.
        $passphrase = match (true) {
            $keys->passphraseMark() === null => 'off',
            $keys->areUnlocked() => 'unlocked',
            default => 'locked',
        };
        $after = LockedPage::after($request);

        return view('taxes.documents', [
            'passphrase' => $passphrase,
            'after' => $after,
            'why' => LockedPage::why($after),
            'wait' => $passphrase === 'locked' && $request->user() instanceof User ? $check->wait($request->user(), $request->ip()) : 0,
            'year' => $taxYear,
            'years' => $years,
            'documents' => $list,
            'supports' => $this->documents->supports($list),
            'removed' => $removed,
            'withFiles' => $list->filter(fn (TaxDocument $d): bool => $d->hasFile())->count(),
            'first' => ! TaxDocument::query()->exists(),
            'adding' => $request->boolean('add') || $list->isNotEmpty() || $tooLarge > 0 || session()->has('errors'),
            'lastYear' => TaxDocument::query()->kept()->where('tax_year', $taxYear - 1)->count(),
            'tooLarge' => $tooLarge > 0 ? DocumentService::tooLarge($tooLarge) : null,
            'pending' => $upgrade->pending(),
            'locked' => $keys->anyLocked(),
            'restoredWithoutKey' => HistoryEntry::query()->where('action', Action::VAULT_RESTORED_WITHOUT_KEY)->latest('id')->first(),
            'kinds' => TaxDocument::KINDS,
            'problems' => $problems,
            'marks' => $marks,
            'lastCheck' => $files->lastCheck(),
        ]);
    }

    /**
     * "Check the files": every stored file hashed against its name and opened,
     * as a backup and "Open" would, and what was found recorded in the history.
     */
    public function check(Request $request, FileProblems $files): RedirectResponse
    {
        [$year] = $this->taxYear($request);
        $found = $files->check();
        $bad = count($files->listed());

        return redirect()->route('taxes.documents', ['year' => $year])
            ->with('status', 'Checked '.Show::count($found['checked'], 'file').' in the data folder: '.($bad === 0 ? 'every one opens.' : Show::count($bad, 'document or attachment', 'documents or attachments').' can\'t be opened.'))
            ->with('status_detail', $bad === 0 ? null : 'Each is listed at the top of this page, with a link to it.');
    }

    public function store(Request $request): RedirectResponse
    {
        $values = $this->validated($request, true);
        $file = $request->file('file');

        return $this->refusing(function () use ($values, $file): RedirectResponse {
            $document = $this->documents->add($values, $file->getClientOriginalName(), (string) file_get_contents($file->getRealPath()));

            return redirect()->route('taxes.documents', ['year' => $document->tax_year])
                ->with('status', 'Added '.$document->title.'.')
                ->with('status_detail', 'It was encrypted before it was written to the data folder.');
        }, $values['tax_year']);
    }

    public function copy(Request $request): RedirectResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'between:1901,2200']]);
        $year = (int) $data['year'];
        $made = $this->documents->copyLastYear($year);

        return redirect()->route('taxes.documents', ['year' => $year])->with('status', $made === 0
            ? 'Nothing was copied: '.($year - 1).' has no document that isn\'t already listed for '.$year.'.'
            : 'Copied '.($year - 1).'\'s list: '.$made.' '.($made === 1 ? 'document' : 'documents').' expected for '.$year.', with no file yet.')
            ->with('status_detail', $made === 0 ? null : 'Each is ticked off when you add its file. Keep never says which documents you should have.');
    }

    public function show(Request $request, TaxDocument $document, TagTotals $totals): View
    {
        $canOpen = null;
        $stored = $document->storedFile;
        $vaultLocked = $stored !== null && $this->vault->isLocked($stored);

        if ($document->hasFile()) {
            // A file there that no longer matches its name is the one that stops backups and exports.
            $damaged = $stored !== null && Vault::store()->has($stored->encrypted_sha256) && ! Vault::store()->matches($stored->encrypted_sha256);
            $canOpen = match (true) {
                $stored === null => false,
                ! $vaultLocked => $this->vault->opens($stored),
                // With the vault locked (Keep 0.7) it can't be said that it opens, but missing or damaged it won't, whoever unlocks it.
                default => $damaged || ! Vault::store()->has($stored->encrypted_sha256) ? false : null,
            };
            $stopsBackups = $canOpen === false && $damaged;
        }

        $tooLarge = (int) $request->query('too_large', 0);
        $linkedTransactions = $document->links()->whereNotNull('transaction_id')->pluck('transaction_id')->map(fn ($id): int => (int) $id)->all();
        $items = $totals->items($document->tax_year)->unique('transaction_id')->values();

        return view('taxes.document', [
            'document' => $document,
            'year' => $document->tax_year,
            'canOpen' => $canOpen,
            'vaultLocked' => $vaultLocked,
            'stopsBackups' => $stopsBackups ?? false,
            'supports' => $this->documents->linkNames($document),
            'kinds' => TaxDocument::KINDS,
            'tags' => TaxTag::query()->orderBy('position')->orderBy('id')->get(),
            'linkedTags' => $document->links()->whereNotNull('tax_tag_id')->pluck('tax_tag_id')->map(fn ($id): int => (int) $id)->all(),
            'items' => $items,
            'linkedTransactions' => $linkedTransactions,
            'adder' => $document->added_by === null ? null : User::query()->whereKey($document->added_by)->value('name'),
            'history' => Describe::entries(History::of('tax_document', $document->id)),
            'tooLarge' => $tooLarge > 0 ? DocumentService::tooLarge($tooLarge) : null,
            'choices' => self::yearChoices($document->tax_year),
        ]);
    }

    public function update(Request $request, TaxDocument $document): RedirectResponse
    {
        $values = $this->validated($request, false);
        $this->documents->update($document, $values);

        return redirect()->route('taxes.documents.show', $document)->with('status', 'Saved '.$document->title.'.');
    }

    public function links(Request $request, TaxDocument $document): RedirectResponse
    {
        $data = $request->validate([
            'tags' => ['array'],
            'tags.*' => ['integer'],
            'transactions' => ['array'],
            'transactions.*' => ['integer'],
        ]);
        $this->documents->link($document, array_map('intval', $data['transactions'] ?? []), array_map('intval', $data['tags'] ?? []));

        return redirect()->to(route('taxes.documents.show', $document).'#supports')->with('status', 'Saved what '.$document->title.' supports.');
    }

    /** The file for a row copied from last year, or a file again for one that can't be opened. */
    public function addFile(Request $request, TaxDocument $document): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file']], ['file.required' => 'Choose the file to add.', 'file.file' => 'Choose the file to add.']);
        $file = $request->file('file');
        $values = [
            'tax_year' => $document->tax_year,
            'title' => $document->title,
            'kind' => $document->kind,
            'from' => $document->from_name,
            'received_on' => $document->received_on?->format('Y-m-d') ?? Clock::today()->format('Y-m-d'),
            'note' => $document->note,
        ];

        try {
            $old = $document->stored_file_id;
            $this->documents->add($values, $file->getClientOriginalName(), (string) file_get_contents($file->getRealPath()), $document);

            if ($old !== null && $old !== $document->stored_file_id) {
                $this->vault->forgetUnused([$old]);
            }
        } catch (FieldRefused $e) {
            return redirect()->to(route('taxes.documents.show', $document).'#file')->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('taxes.documents', ['year' => $document->tax_year])->with('status', 'Added the file of '.$document->title.'.')
            ->with('status_detail', 'It was encrypted before it was written to the data folder.');
    }

    /**
     * The file, decrypted as it is sent, after the whole of it has been
     * checked against its SHA-256. One that can't be opened sends nothing:
     * its details say so (mockup document-cant-open).
     */
    public function open(TaxDocument $document): StreamedResponse|RedirectResponse
    {
        $file = $document->storedFile;

        if ($file === null) {
            return redirect()->route('taxes.documents.show', $document);
        }

        try {
            $this->vault->check($file);
        } catch (VaultException) {
            return redirect()->route('taxes.documents.show', $document);
        }

        return FileResponse::make($document->original_name ?? Str::slug($document->title).'.'.AttachmentType::extension((string) $document->media_type), (string) $document->media_type, $file->plain_bytes, fn (callable $sink) => $this->vault->stream($file, $sink));
    }

    public function remove(TaxDocument $document): RedirectResponse
    {
        $this->documents->remove($document);

        return redirect()->route('taxes.documents', ['year' => $document->tax_year])->with('status', 'Moved '.$document->title.' to Removed.')
            ->with('status_detail', 'It stays there for 30 days, then goes with its file. Until then you can bring it back. A backup made before now still has it.');
    }

    public function restore(TaxDocument $document): RedirectResponse
    {
        $this->documents->restore($document);

        return redirect()->route('taxes.documents', ['year' => $document->tax_year])->with('status', 'Brought back '.$document->title.'.');
    }

    public function confirmDelete(TaxDocument $document): View
    {
        return view('taxes.document-delete', ['document' => $document, 'year' => $document->tax_year]);
    }

    public function destroy(TaxDocument $document): RedirectResponse
    {
        $year = $document->tax_year;
        $title = $document->title;
        $this->documents->delete($document);

        return redirect()->route('taxes.documents', ['year' => $year])->with('status', 'Removed '.$title.' for good.')
            ->with('status_detail', 'Its file was deleted from the data folder. The history keeps a record of it. A backup made before now still has it.');
    }

    /**
     * "Download all documents for 2026": a ZIP of the year's files,
     * decrypted. Every file is checked first; if one can't be opened, nothing
     * is sent and the page says which.
     */
    public function download(Request $request): StreamedResponse|RedirectResponse
    {
        [$year] = $this->taxYear($request);
        $documents = TaxDocument::query()->kept()->with('storedFile')->where('tax_year', $year)->whereNotNull('stored_file_id')->orderBy('id')->get();

        if ($documents->isEmpty()) {
            return redirect()->route('taxes.documents', ['year' => $year])->with('status', 'No document for '.$year.' has a file yet. Nothing was downloaded.');
        }

        foreach ($documents as $document) {
            if ($document->storedFile === null || ! $this->vault->opens($document->storedFile)) {
                return redirect()->route('taxes.documents', ['year' => $year])->withErrors(['form' => 'Nothing was downloaded. The document “'.$document->title.'” can\'t be opened with this install\'s key. See the document, or remove it.']);
            }
        }

        History::record(Action::TAX_DOCUMENTS_DOWNLOADED, 'tax_year', $year, null, ['documents' => $documents->count(), 'how' => 'download']);
        $names = DocumentsYear::zipNames($documents);
        $vault = $this->vault;
        $at = Clock::now();

        $response = new StreamedResponse(static function () use ($documents, $names, $vault, $at): void {
            $zip = new ZipStream(static function (string $bytes): void {
                echo $bytes;
                flush();
            }, $at);

            foreach ($documents as $document) {
                $zip->add($names[$document->id], static fn (callable $write) => $vault->stream($document->storedFile, $write));
            }

            $zip->finish();
        }, 200, [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'documents-'.$year.'.zip'));

        return $response;
    }

    /** @return list<int> */
    public static function yearChoices(int $year): array
    {
        $current = (int) Clock::today()->format('Y');
        $choices = array_values(array_unique([...range(max($year, $current) + 1, min($year, $current) - 2), $year]));
        rsort($choices);

        return $choices;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $withFile): array
    {
        $rules = [
            'year' => ['required', 'integer', 'between:1900,2200'],
            'title' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'string', ValidationRule::in(array_keys(TaxDocument::KINDS))],
            'from' => ['nullable', 'string', 'max:255'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];

        if ($withFile) {
            $rules['file'] = ['required', 'file'];
        }

        $data = $request->validate($rules, [
            'year.required' => 'Choose the tax year it is for.',
            'title.required' => 'Enter a title, such as "Wage statement from Brightline Logistics".',
            'kind.required' => 'Choose its kind.',
            'kind.in' => 'Choose its kind.',
            'received_on.date_format' => 'Enter the date it was received, or leave it empty.',
            'file.required' => 'Choose the file to add.',
            'file.file' => 'Choose the file to add.',
        ]);

        return [
            'tax_year' => (int) $data['year'],
            'title' => (string) $data['title'],
            'kind' => (string) $data['kind'],
            'from' => $data['from'] ?? null,
            'received_on' => $data['received_on'] ?? null,
            'note' => $data['note'] ?? null,
        ];
    }

    /** @param  \Closure(): RedirectResponse  $action */
    private function refusing(\Closure $action, int $year): RedirectResponse
    {
        try {
            return $action();
        } catch (FieldRefused $e) {
            return redirect()->to(route('taxes.documents', ['year' => $year]).'#add')->withInput()->withErrors([$e->field => $e->getMessage()]);
        }
    }
}

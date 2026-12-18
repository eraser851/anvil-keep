<?php

namespace App\Taxes;

use App\Attachments\AttachmentType;
use App\Models\TaxDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A tax year's documents, as Taxes › Documents, the Year tab and the package
 * list them (Keep 0.6, plan sections B and F): those not removed, in the
 * order they were added, each with its reference (DOC-1, DOC-2...) in that
 * order, which names it in the package's CSVs and in its "documents" folder.
 */
final class DocumentsYear
{
    /** @return Collection<int, TaxDocument> */
    public function documents(int $year): Collection
    {
        return TaxDocument::query()->kept()->with('storedFile')->where('tax_year', $year)->orderBy('id')->get();
    }

    /**
     * Each document's reference.
     *
     * @return array<int, string> document id => "DOC-1"
     */
    public function references(int $year): array
    {
        $refs = [];
        $n = 0;

        foreach (TaxDocument::query()->kept()->where('tax_year', $year)->orderBy('id')->pluck('id') as $id) {
            $refs[(int) $id] = 'DOC-'.++$n;
        }

        return $refs;
    }

    /**
     * The name of each document's file in a ZIP: "documents/DOC-1-brightline-
     * logistics-wage-and-tax-statement.pdf", by its reference among the
     * year's documents (so never the name it came with, which could be
     * anything).
     *
     * @param  Collection<int, TaxDocument>  $documents
     * @return array<int, string> document id => name
     */
    public static function zipNames(Collection $documents): array
    {
        $names = [];
        $refs = [];

        foreach ($documents->pluck('tax_year')->unique() as $year) {
            $refs += (new self)->references((int) $year);
        }

        foreach ($documents as $document) {
            $slug = Str::limit(Str::slug($document->title), 80, '');
            $extension = $document->media_type === null ? 'bin' : AttachmentType::extension($document->media_type);
            $names[$document->id] = 'documents/'.($refs[$document->id] ?? 'DOC-'.$document->id).($slug === '' ? '' : '-'.$slug).'.'.$extension;
        }

        return $names;
    }
}

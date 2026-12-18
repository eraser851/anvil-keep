<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A package made for a tax year (Keep 0.6, plan section F, Z16). The ZIP is
 * not kept; this row keeps when it was made, by whom, its manifest's SHA-256,
 * its sections, and what each of its rows was (contents: reference key =>
 * the row's fingerprint and a short description), so the year can say what
 * changed since.
 *
 * @property int $id
 * @property int $tax_year
 * @property CarbonImmutable $made_at
 * @property int|null $made_by
 * @property string $manifest_sha256
 * @property string $sections comma-separated
 * @property bool $with_documents
 * @property array<string, array{0: string, 1: string}> $contents
 */
#[Unguarded]
class TaxPackage extends Model
{
    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'made_at' => 'immutable_datetime',
            'made_by' => 'integer',
            'with_documents' => 'boolean',
            'contents' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return list<string> */
    public function sectionList(): array
    {
        return array_values(array_filter(explode(',', $this->sections)));
    }
}

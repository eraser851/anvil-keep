<?php

namespace App\Taxes;

use App\History\Action;
use App\History\History;
use App\Models\TaxDocument;
use App\Models\TaxManualItem;
use App\Models\TaxTag;
use App\Money\Money;
use App\Support\Saving;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gifts not in money, typed by hand (Keep 0.6, plan section D, Z13): a date,
 * a tax year, the recipient, what was given and the value the person states,
 * under a tag for charitable giving. Keep values nothing. Each is added,
 * changed and removed in its own history.
 */
final class ManualItemService
{
    /**
     * @param  array{tax_year: int, tag: TaxTag, date: string, recipient: string, description: string|null, amount: Money, note?: string|null, document?: int|null}  $values
     */
    public function add(array $values): TaxManualItem
    {
        return DB::transaction(function () use ($values): TaxManualItem {
            $item = new TaxManualItem;
            $this->fill($item, $values, true);
            $item->save();
            History::record(Action::TAX_ITEM_ADDED, 'tax_manual_item', $item->id, null, $item->load('tag')->snapshot());

            return $item;
        });
    }

    /**
     * @param  array{tax_year: int, tag: TaxTag, date: string, recipient: string, description: string|null, amount: Money, note?: string|null, document?: int|null}  $values
     */
    public function update(TaxManualItem $item, array $values): TaxManualItem
    {
        return Saving::run(function () use ($item, $values): TaxManualItem {
            $item->refresh();
            $values['tag']->refresh();

            $before = $item->load('tag')->snapshot();
            $this->fill($item, $values, $values['tag']->id !== $item->tax_tag_id);

            if (! $item->isDirty()) {
                return $item;
            }

            $item->save();
            $after = $item->load('tag')->snapshot();
            $changed = array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before)));
            History::record(Action::TAX_ITEM_EDITED, 'tax_manual_item', $item->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));

            return $item;
        });
    }

    public function remove(TaxManualItem $item): void
    {
        Saving::run(function () use ($item): void {
            $item->refresh();

            $before = $item->load('tag')->snapshot();
            $id = $item->id;
            $item->delete();
            History::record(Action::TAX_ITEM_REMOVED, 'tax_manual_item', $id, $before, null);
        });
    }

    /**
     * The tags a gift not in money can go under: those for charitable giving
     * that aren't retired.
     *
     * @return Collection<int, TaxTag>
     */
    public static function tags()
    {
        return TaxTag::query()->where('purpose', TagPurpose::Charitable->value)->whereNull('retired_at')->orderBy('position')->orderBy('id')->get();
    }

    /** @param  array<string, mixed>  $values */
    private function fill(TaxManualItem $item, array $values, bool $newTag): void
    {
        $tag = $values['tag'];

        if ($newTag && ($tag->purpose !== TagPurpose::Charitable || $tag->isRetired())) {
            throw new FieldRefused('Choose a tag for charitable giving that isn\'t retired.', 'tag');
        }

        if (! $values['amount']->isPositive()) {
            throw new FieldRefused('Enter the value you state for it, more than '.Money::zero()->format().'.', 'amount');
        }

        $item->tax_year = (int) $values['tax_year'];
        $item->tax_tag_id = $tag->id;
        $item->date = $values['date'];
        $item->recipient = trim((string) $values['recipient']);
        $description = trim((string) ($values['description'] ?? ''));
        $item->description = $description === '' ? null : $description;
        $item->amount_minor = $values['amount']->minor();
        $note = trim((string) ($values['note'] ?? ''));
        $item->note = $note === '' ? null : $note;

        // Keep 0.6, the vault: the document it came with (a receipt), if the person names one.
        if (array_key_exists('document', $values)) {
            $document = $values['document'] === null ? null : TaxDocument::query()->kept()->find((int) $values['document']);
            $item->tax_document_id = $document?->id;
            $item->unsetRelation('document');
        }
    }
}

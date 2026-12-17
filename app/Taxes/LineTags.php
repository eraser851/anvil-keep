<?php

namespace App\Taxes;

use App\History\Action;
use App\History\History;
use App\Models\TaxTag;
use App\Models\TaxTagDismissal;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Models\TransactionSplit;

/**
 * A split transaction's lines are written again whenever they change
 * (App\Transactions\SplitService). Their tax tags, and the tags the person
 * took off them, belong to the line by its place (line 1, line 2...): this
 * keeps them across the rewrite (Keep 0.6, plan section A). A line taken
 * away takes its tags with it, in the history; a line whose category is new
 * takes that category's suggested tag.
 */
final class LineTags
{
    /**
     * @return array<int, array{category_id: int|null, links: list<array<string, mixed>>, dismissed: list<array<string, mixed>>}> by line position
     */
    public static function before(Transaction $transaction): array
    {
        $lines = TransactionSplit::query()->where('transaction_id', $transaction->id)->get()->keyBy('id');
        $kept = [];

        foreach ($lines as $line) {
            $kept[$line->position] = ['category_id' => $line->category_id, 'links' => [], 'dismissed' => []];
        }

        foreach (TaxTagLink::query()->whereIn('transaction_split_id', $lines->keys())->orderBy('id')->get() as $link) {
            $kept[$lines[$link->transaction_split_id]->position]['links'][] = $link->only(['tax_tag_id', 'set_by', 'rule_id', 'category_id', 'tax_year', 'moved_reason', 'created_at']);
        }

        foreach (TaxTagDismissal::query()->whereIn('transaction_split_id', $lines->keys())->get() as $gone) {
            $kept[$lines[$gone->transaction_split_id]->position]['dismissed'][] = $gone->only(['tax_tag_id', 'rule_id']);
        }

        return $kept;
    }

    /**
     * @param  array<int, array{category_id: int|null, links: list<array<string, mixed>>, dismissed: list<array<string, mixed>>}>  $kept
     * @param  list<array{tax_tag_id: int, rule_id: int|null}>  $everyLine  tags taken off the whole transaction, kept off every new line
     */
    public static function after(Transaction $transaction, array $kept, string $batch, array $everyLine = []): void
    {
        $lines = TransactionSplit::query()->where('transaction_id', $transaction->id)->orderBy('position')->get()->keyBy('position');

        foreach ($lines as $line) {
            foreach ($everyLine as $gone) {
                TaxTagDismissal::query()->firstOrCreate(['tax_tag_id' => $gone['tax_tag_id'], 'transaction_split_id' => $line->id], ['rule_id' => $gone['rule_id']]);
            }
        }

        foreach ($kept as $position => $was) {
            $line = $lines->get($position);

            if ($line === null) {
                foreach ($was['links'] as $link) {
                    History::record(Action::TRANSACTION_UNTAGGED, 'transaction', $transaction->id, [
                        'tag' => TaxTag::query()->find($link['tax_tag_id'])?->name,
                        'set_by' => $link['set_by'],
                        'line' => $position,
                    ], ['why' => 'line'], ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch]);
                }

                continue;
            }

            foreach ($was['links'] as $link) {
                TaxTagLink::query()->create($link + ['transaction_split_id' => $line->id]);
            }

            foreach ($was['dismissed'] as $gone) {
                TaxTagDismissal::query()->create($gone + ['transaction_split_id' => $line->id]);
            }
        }

        foreach ($lines as $position => $line) {
            if (! isset($kept[$position]) || $kept[$position]['category_id'] !== $line->category_id) {
                app(TagService::class)->fromCategory($line, $batch);
            }
        }
    }
}

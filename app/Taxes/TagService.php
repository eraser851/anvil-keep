<?php

namespace App\Taxes;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\KeepSetting;
use App\Models\Rule;
use App\Models\TaxManualItem;
use App\Models\TaxTag;
use App\Models\TaxTagDismissal;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Rules\RuleService;
use App\Rules\RuleSubject;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use Illuminate\Support\Collection;

/**
 * Tax tags (Keep 0.6, KEEP_0.6_PLAN.md section A; decisions Z2 to Z6), kept
 * by these rules:
 *
 * - A tag goes on a transaction that isn't split, or on a split line; never
 *   on a split transaction as a whole, a transfer or a trade leg (Z6). Each
 *   tag once per item, any number of tags per item.
 * - Who set it is kept: you, a rule ("add a tag") or a category's suggested
 *   tag. A category's tag is added when a transaction is saved by hand or
 *   imported in that category, or put in it by the person (a new category,
 *   never an unchanged save); past transactions only through a preview.
 *   A rule's tag is added on import, and on the past through "Apply to past".
 * - Your own choices win (Z4): a tag the person takes off an item is
 *   remembered, and no rule and no category adds it to that item again.
 *   Adding it again by hand forgets that.
 * - A retired tag stays on its items and in their totals; nothing new takes it.
 * - The tax year is the year of the item's date unless the person moved it,
 *   with a reason (Z5): one choice per transaction, kept on each of its tags
 *   (on the whole or on its lines). Keep never moves an item by itself.
 * - Every tag put on or taken off, and every move, is in the transaction's
 *   history, with who or what did it.
 */
final class TagService
{
    /** keep_settings: the starter list has been offered (Z3, "offered once"). */
    public const STARTER_OFFERED = 'tax_starter_offered';

    // ---------------------------------------------------------------------
    // The list

    /** @return Collection<int, TaxTag> every tag, in the list's order */
    public function all(): Collection
    {
        return TaxTag::query()->orderBy('position')->orderBy('id')->get();
    }

    /** @return Collection<int, TaxTag> the tags not retired, in order: what a picker offers */
    public function usable(): Collection
    {
        return TaxTag::query()->whereNull('retired_at')->orderBy('position')->orderBy('id')->get();
    }

    public function starterOffered(): bool
    {
        return KeepSetting::query()->where('name', self::STARTER_OFFERED)->exists() || TaxTag::query()->exists();
    }

    public function markStarterOffered(): void
    {
        KeepSetting::query()->updateOrCreate(['name' => self::STARTER_OFFERED], ['value' => '1']);
    }

    public function add(string $name, TagPurpose $purpose, ?string $note = null): TaxTag
    {
        return Saving::run(function () use ($name, $purpose, $note): TaxTag {
            $name = $this->checkedName($name, null);
            $tag = TaxTag::query()->create([
                'name' => $name,
                'purpose' => $purpose,
                'note' => self::text($note),
                'position' => (int) TaxTag::query()->max('position') + 1,
            ]);
            History::record(Action::TAX_TAG_ADDED, 'tax_tag', $tag->id, null, $tag->snapshot());
            $this->markStarterOffered();

            return $tag;
        });
    }

    /**
     * Add the starter tags ticked (Z3), in the list's order. Names already
     * there are skipped.
     *
     * @param  list<string>  $names
     * @return int how many were added
     */
    public function addStarters(array $names): int
    {
        return Saving::run(function () use ($names): int {
            $added = 0;

            foreach (StarterTags::all() as $name => $purpose) {
                if (in_array($name, $names, true) && ! $this->nameTaken($name, null)) {
                    $this->add($name, $purpose);
                    $added++;
                }
            }

            $this->markStarterOffered();

            return $added;
        });
    }

    public function edit(TaxTag $tag, string $name, TagPurpose $purpose, ?string $note): TaxTag
    {
        return Saving::run(function () use ($tag, $name, $purpose, $note): TaxTag {
            $tag->refresh();

            $before = $tag->snapshot();
            $tag->name = $this->checkedName($name, $tag->id);
            $tag->purpose = $purpose;
            $tag->note = self::text($note);
            $tag->save();
            $after = $tag->snapshot();
            $changed = array_keys(array_filter($after, static fn ($v, $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                History::record(Action::TAX_TAG_EDITED, 'tax_tag', $tag->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }

            return $tag;
        });
    }

    /** One place up or down in the list. */
    public function move(TaxTag $tag, string $direction): void
    {
        Saving::run(function () use ($tag, $direction): void {
            foreach ($this->all() as $i => $each) {
                if ($each->position !== $i + 1) {
                    $each->position = $i + 1;
                    $each->save();
                }
            }

            $tag->refresh();
            $neighbour = TaxTag::query()->where('position', $direction === 'up' ? $tag->position - 1 : $tag->position + 1)->first();

            if ($neighbour === null) {
                return;
            }

            [$tag->position, $neighbour->position] = [$neighbour->position, $tag->position];
            $tag->save();
            $neighbour->save();
            History::record(Action::TAX_TAG_EDITED, 'tax_tag', $tag->id, ['position' => $neighbour->position], ['position' => $tag->position]);
        });
    }

    public function isUsed(TaxTag $tag): bool
    {
        return TaxTagLink::query()->where('tax_tag_id', $tag->id)->exists()
            || TaxManualItem::query()->where('tax_tag_id', $tag->id)->exists();
    }

    /** Retire a tag: it stays on its items and counts in their totals; no new item takes it. */
    public function retire(TaxTag $tag): void
    {
        Saving::run(function () use ($tag): void {
            $tag->refresh();

            if ($tag->isRetired()) {
                return;
            }

            $tag->retired_at = Clock::utc();
            $tag->save();
            History::record(Action::TAX_TAG_RETIRED, 'tax_tag', $tag->id, null, ['name' => $tag->name]);
        });
    }

    public function restore(TaxTag $tag): void
    {
        Saving::run(function () use ($tag): void {
            $tag->refresh();

            if (! $tag->isRetired()) {
                return;
            }

            $tag->retired_at = null;
            $tag->save();
            History::record(Action::TAX_TAG_RESTORED, 'tax_tag', $tag->id, null, ['name' => $tag->name]);
        });
    }

    /** Delete a tag never used. A used one can only be retired. */
    public function delete(TaxTag $tag): void
    {
        Saving::run(function () use ($tag): void {
            $tag->refresh();

            if ($this->isUsed($tag)) {
                throw new KeepException("{$tag->name} is on some items, so it can only be retired: it stays on them and in their totals.");
            }

            $before = $tag->snapshot();
            $id = $tag->id;
            TaxTagDismissal::query()->where('tax_tag_id', $id)->delete();
            $tag->delete();
            History::record(Action::TAX_TAG_DELETED, 'tax_tag', $id, $before, null);
        });
    }

    // ---------------------------------------------------------------------
    // Tags on items

    /** Whether an item can carry a tag at all (Z6). */
    public static function canCarry(Transaction|TransactionSplit $item): bool
    {
        if ($item instanceof TransactionSplit) {
            $parent = $item->transaction;

            return ! $parent->isTransfer() && ! $parent->isTradeLeg();
        }

        return ! $item->isTransfer() && ! $item->isTradeLeg() && ! $item->isSplit();
    }

    /** Why an item can't carry a tag, or null. */
    public static function refusal(Transaction $transaction): ?string
    {
        return match (true) {
            $transaction->isTransfer() => 'A transfer takes no tag: it isn\'t money spent or received.',
            $transaction->isTradeLeg() => 'The cash of a buy or a sale takes no tag.',
            $transaction->isSplit() => 'A split transaction\'s tags are on its lines.',
            default => null,
        };
    }

    /** @return Collection<int, TaxTagLink> */
    public function linksOn(Transaction|TransactionSplit $item): Collection
    {
        return TaxTagLink::query()->with(['tag', 'rule', 'category.group'])
            ->where($item instanceof TransactionSplit ? 'transaction_split_id' : 'transaction_id', $item->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Every tag on a transaction: on it as a whole, or on its lines.
     *
     * @return Collection<int, TaxTagLink>
     */
    public function linksOfTransaction(Transaction $transaction): Collection
    {
        return TaxTagLink::query()->with(['tag', 'line'])
            ->where(fn ($q) => $q->where('transaction_id', $transaction->id)
                ->orWhereIn('transaction_split_id', TransactionSplit::query()->where('transaction_id', $transaction->id)->select('id')))
            ->orderBy('id')
            ->get();
    }

    /**
     * Put a tag on an item. Returns null, changing nothing, when the item
     * can't carry it, already has it, the tag is retired, or (for a rule or a
     * category) the person once took it off this item.
     */
    public function put(Transaction|TransactionSplit $item, TaxTag $tag, string $setBy = TaxTagLink::BY_YOU, ?Rule $rule = null, ?Category $category = null, ?string $batch = null): ?TaxTagLink
    {
        if ($tag->isRetired() || ! self::canCarry($item)) {
            return null;
        }

        $column = $item instanceof TransactionSplit ? 'transaction_split_id' : 'transaction_id';

        if (TaxTagLink::query()->where('tax_tag_id', $tag->id)->where($column, $item->id)->exists()) {
            return null;
        }

        $dismissal = TaxTagDismissal::query()->where('tax_tag_id', $tag->id)->where($column, $item->id);

        if ($setBy !== TaxTagLink::BY_YOU && $dismissal->exists()) {
            return null;
        }

        if ($setBy === TaxTagLink::BY_YOU) {
            $dismissal->delete();
        }

        $transaction = $item instanceof TransactionSplit ? $item->transaction : $item;
        // A new tag counts in the year the transaction was moved to, if it was (Z5: one choice per transaction).
        $moved = $this->linksOfTransaction($transaction)->first(fn (TaxTagLink $l): bool => $l->tax_year !== null);

        $link = TaxTagLink::query()->create([
            'tax_tag_id' => $tag->id,
            $column => $item->id,
            'set_by' => $setBy,
            'rule_id' => $setBy === TaxTagLink::BY_RULE ? $rule?->id : null,
            'category_id' => $setBy === TaxTagLink::BY_CATEGORY ? $category?->id : null,
            'tax_year' => $moved?->tax_year,
            'moved_reason' => $moved?->moved_reason,
        ]);

        History::record(Action::TRANSACTION_TAGGED, 'transaction', $transaction->id, null, array_filter([
            'tag' => $tag->name,
            'set_by' => $setBy,
            'rule' => $setBy === TaxTagLink::BY_RULE ? $rule?->name : null,
            'category' => $setBy === TaxTagLink::BY_CATEGORY ? $category?->label() : null,
            'line' => $item instanceof TransactionSplit ? $item->position : null,
        ], static fn ($v): bool => $v !== null), ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch]);

        return $link;
    }

    /**
     * Take a tag off an item. By the person ("you"), it is remembered so no
     * rule or category adds it again; "split", "unsplit" or "transfer" say
     * Keep took it off because the item changed.
     */
    public function takeOff(TaxTagLink $link, string $why = 'you', ?string $batch = null): void
    {
        $link->loadMissing(['tag', 'line.transaction', 'transaction', 'rule']);
        $transaction = $link->transaction ?? $link->line?->transaction;

        if ($why === 'you') {
            TaxTagDismissal::query()->updateOrCreate(
                ['tax_tag_id' => $link->tax_tag_id, $link->transaction_split_id !== null ? 'transaction_split_id' : 'transaction_id' => $link->transaction_split_id ?? $link->transaction_id],
                ['rule_id' => $link->rule_id],
            );
        }

        $old = array_filter([
            'tag' => $link->tag->name,
            'set_by' => $link->set_by,
            'rule' => $link->rule?->name,
            'line' => $link->line?->position,
        ], static fn ($v): bool => $v !== null);

        $link->delete();

        if ($transaction !== null) {
            History::record(Action::TRANSACTION_UNTAGGED, 'transaction', $transaction->id, $old, ['why' => $why], ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch]);
        }
    }

    /**
     * The picker on a transaction's (or a line's) page: the tags ticked, by
     * you. A tag unticked is taken off and remembered; a retired tag left
     * ticked stays.
     *
     * @param  list<int>  $tagIds
     * @return array{added: int, removed: int}
     */
    public function choose(Transaction|TransactionSplit $item, array $tagIds, ?string $batch = null): array
    {
        return Saving::run(function () use ($item, $tagIds, $batch): array {
            $item->refresh();

            $batch ??= History::batch();
            $have = $this->linksOn($item);
            $added = 0;
            $removed = 0;

            foreach ($have as $link) {
                if (! in_array($link->tax_tag_id, $tagIds, true)) {
                    $this->takeOff($link, 'you', $batch);
                    $removed++;
                }
            }

            foreach (TaxTag::query()->whereIn('id', $tagIds)->orderBy('position')->get() as $tag) {
                if ($have->contains('tax_tag_id', $tag->id)) {
                    continue;
                }

                if ($tag->isRetired()) {
                    throw new KeepException("{$tag->name} is retired: bring it back on Taxes › Tags to use it again.");
                }

                if (! self::canCarry($item)) {
                    throw new KeepException(self::refusal($item instanceof TransactionSplit ? $item->transaction : $item) ?? 'This takes no tag.');
                }

                if ($this->put($item, $tag, TaxTagLink::BY_YOU, batch: $batch) !== null) {
                    $added++;
                }
            }

            return ['added' => $added, 'removed' => $removed];
        });
    }

    /**
     * The bulk bar's "Tag": add or remove one tag on every transaction ticked,
     * set by you. A split transaction is skipped (its lines are tagged on its
     * page), and so is a transfer or the cash of a buy or a sale.
     *
     * @param  list<int>  $ids
     * @return array{changed: int, unchanged: int, split: int, transfer: int}
     */
    public function bulk(array $ids, TaxTag $tag, bool $add): array
    {
        return Saving::run(function () use ($ids, $tag, $add): array {
            $tag->refresh();

            if ($add && $tag->isRetired()) {
                throw new KeepException("{$tag->name} is retired: bring it back on Taxes › Tags to use it again.");
            }

            $batch = History::batch();
            $result = ['changed' => 0, 'unchanged' => 0, 'split' => 0, 'transfer' => 0];

            foreach (Transaction::query()->with('splits')->whereIn('id', $ids)->orderBy('date')->orderBy('id')->get() as $transaction) {
                if ($transaction->isSplit()) {
                    $result['split']++;

                    continue;
                }

                if ($transaction->isTransfer() || $transaction->isTradeLeg()) {
                    $result['transfer']++;

                    continue;
                }

                if ($add) {
                    $done = $this->put($transaction, $tag, TaxTagLink::BY_YOU, batch: $batch) !== null;
                } else {
                    $link = TaxTagLink::query()->where('tax_tag_id', $tag->id)->where('transaction_id', $transaction->id)->first();
                    $done = $link !== null;

                    if ($link !== null) {
                        $this->takeOff($link, 'you', $batch);
                    }
                }

                $result[$done ? 'changed' : 'unchanged']++;
            }

            return $result;
        });
    }

    // ---------------------------------------------------------------------
    // Automatic tags (Z4)

    /**
     * A category's suggested tag, on an item just saved, imported or put in
     * that category. Nothing for a category with no tag, a retired tag or an
     * item the person took that tag off.
     */
    public function fromCategory(Transaction|TransactionSplit $item, ?string $batch = null): ?TaxTagLink
    {
        if ($item->category_id === null) {
            return null;
        }

        $category = Category::query()->with(['group', 'suggestedTag'])->find($item->category_id);

        if ($category?->suggestedTag === null) {
            return null;
        }

        return $this->put($item, $category->suggestedTag, TaxTagLink::BY_CATEGORY, category: $category, batch: $batch);
    }

    /** A category's tag on a split transaction's lines in that category. */
    public function linesFromCategory(Transaction $transaction, ?string $batch = null): void
    {
        foreach (TransactionSplit::query()->where('transaction_id', $transaction->id)->orderBy('position')->get() as $line) {
            $this->fromCategory($line, $batch);
        }
    }

    /**
     * The rules' "add a tag", on a transaction just imported: each rule that
     * is on and matches adds its tag; when two add the same tag, the first in
     * order is named.
     *
     * @param  Collection<int, Rule>|null  $rules
     * @return int how many tags were added
     */
    public function fromRules(Transaction $transaction, ?Collection $rules = null, ?string $batch = null): int
    {
        if (! self::canCarry($transaction)) {
            return 0;
        }

        $added = 0;
        $subject = RuleSubject::of($transaction);
        $seen = [];

        foreach ($rules ?? app(RuleService::class)->all() as $rule) {
            if (! $rule->enabled || ! $rule->setsTag() || isset($seen[$rule->tax_tag_id]) || ! app(RuleService::class)->matches($rule, $subject)) {
                continue;
            }

            $seen[$rule->tax_tag_id] = true;
            $tag = TaxTag::query()->find($rule->tax_tag_id);

            if ($tag !== null && $this->put($transaction, $tag, TaxTagLink::BY_RULE, $rule, batch: $batch) !== null) {
                $added++;
            }
        }

        return $added;
    }

    /**
     * The past items a rule (or the rules) would tag: transactions with the
     * bank's text in accounts in use, not split, not a transfer or trade leg,
     * that the rule matches and that don't have its tag, leaving out any the
     * person took the tag off.
     *
     * @return list<array{transaction: Transaction, rule: Rule, tag: TaxTag}>
     */
    public function rulePast(?Rule $only = null): array
    {
        $rules = $only === null ? app(RuleService::class)->all()->filter(fn (Rule $r): bool => $r->enabled) : new Collection([$only]);
        $rules = $rules->filter(fn (Rule $r): bool => $r->setsTag())->values();

        if ($rules->isEmpty()) {
            return [];
        }

        $tags = TaxTag::query()->whereIn('id', $rules->pluck('tax_tag_id'))->whereNull('retired_at')->get()->keyBy('id');
        $have = TaxTagLink::query()->whereIn('tax_tag_id', $tags->keys())->whereNotNull('transaction_id')->get(['tax_tag_id', 'transaction_id'])
            ->map(fn (TaxTagLink $l): string => $l->tax_tag_id.'|'.$l->transaction_id)->flip();
        $gone = TaxTagDismissal::query()->whereIn('tax_tag_id', $tags->keys())->whereNotNull('transaction_id')->get(['tax_tag_id', 'transaction_id'])
            ->map(fn (TaxTagDismissal $d): string => $d->tax_tag_id.'|'.$d->transaction_id)->flip();

        $candidates = Transaction::query()
            ->whereNull('transfer_peer_id')
            ->whereNull('investment_activity_id')
            ->whereNotNull('bank_text')
            ->whereIn('account_id', Account::query()->active()->select('id'))
            ->whereDoesntHave('splits')
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $out = [];
        $service = app(RuleService::class);

        foreach ($candidates as $transaction) {
            $subject = RuleSubject::of($transaction);
            $seen = [];

            foreach ($rules as $rule) {
                $key = $rule->tax_tag_id.'|'.$transaction->id;

                if (isset($seen[$rule->tax_tag_id]) || ! $tags->has($rule->tax_tag_id) || ! $service->matches($rule, $subject)) {
                    continue;
                }

                $seen[$rule->tax_tag_id] = true;

                if (! isset($have[$key]) && ! isset($gone[$key])) {
                    $out[] = ['transaction' => $transaction, 'rule' => $rule, 'tag' => $tags[$rule->tax_tag_id]];
                }
            }
        }

        return $out;
    }

    /**
     * The past items in a category without its suggested tag, from a day
     * (or all of them): whole transactions in it and split lines in it,
     * leaving out transfers, trade legs and items the person took the tag off.
     *
     * @return Collection<int, Transaction|TransactionSplit>
     */
    public function categoryPast(Category $category, ?string $from = null): Collection
    {
        $tag = $category->suggestedTag;

        if ($tag === null || $tag->isRetired()) {
            return new Collection;
        }

        $whole = Transaction::query()->with('account')
            ->where('category_id', $category->id)
            ->whereNull('transfer_peer_id')
            ->whereNull('investment_activity_id')
            ->whereDoesntHave('splits')
            ->when($from !== null, fn ($q) => $q->where('date', '>=', $from))
            ->whereNotIn('id', TaxTagLink::query()->where('tax_tag_id', $tag->id)->whereNotNull('transaction_id')->select('transaction_id'))
            ->whereNotIn('id', TaxTagDismissal::query()->where('tax_tag_id', $tag->id)->whereNotNull('transaction_id')->select('transaction_id'))
            ->get();

        $lines = TransactionSplit::query()->with('transaction.account')
            ->where('category_id', $category->id)
            ->whereHas('transaction', fn ($q) => $q->whereNull('transfer_peer_id')->whereNull('investment_activity_id')->when($from !== null, fn ($q) => $q->where('date', '>=', $from)))
            ->whereNotIn('id', TaxTagLink::query()->where('tax_tag_id', $tag->id)->whereNotNull('transaction_split_id')->select('transaction_split_id'))
            ->whereNotIn('id', TaxTagDismissal::query()->where('tax_tag_id', $tag->id)->whereNotNull('transaction_split_id')->select('transaction_split_id'))
            ->get();

        return $whole->concat($lines)
            ->sortBy(fn (Transaction|TransactionSplit $i): string => DateOnly::text(($i instanceof TransactionSplit ? $i->transaction : $i)->date).sprintf('%012d%04d', $i instanceof TransactionSplit ? $i->transaction_id : $i->id, $i instanceof TransactionSplit ? $i->position : 0))
            ->values();
    }

    /** Tag the past items categoryPast() lists, "by category". */
    public function applyCategoryPast(Category $category, ?string $from = null): int
    {
        return Saving::run(function () use ($category, $from): int {
            $batch = History::batch();
            $done = 0;

            foreach ($this->categoryPast($category, $from) as $item) {
                if ($this->put($item, $category->suggestedTag, TaxTagLink::BY_CATEGORY, category: $category, batch: $batch) !== null) {
                    $done++;
                }
            }

            return $done;
        });
    }

    /** Set (or clear) a category's suggested tag. Past items are only tagged through the preview. */
    public function suggest(Category $category, ?TaxTag $tag): void
    {
        Saving::run(function () use ($category, $tag): void {
            $category->refresh();
            $tag?->refresh();

            if ($tag !== null && $tag->isRetired() && $category->suggested_tax_tag_id !== $tag->id) {
                throw new KeepException("{$tag->name} is retired: bring it back on Taxes › Tags to use it again.");
            }

            $before = $category->suggestedTag?->name;
            $category->suggested_tax_tag_id = $tag?->id;
            $category->save();

            if ($before !== $tag?->name) {
                History::record(Action::CATEGORY_EDITED, 'category', $category->id, ['suggested_tag' => $before], ['suggested_tag' => $tag?->name]);
            }
        });
    }

    // ---------------------------------------------------------------------
    // Splitting, transfers and deleting

    /**
     * Before a transaction is split: the tags on it as a whole, to go on the
     * lines chosen (all of them by default), set by you.
     *
     * @return Collection<int, TaxTagLink>
     */
    public function wholeLinks(Transaction $transaction): Collection
    {
        return TaxTagLink::query()->with('tag')->where('transaction_id', $transaction->id)->orderBy('id')->get();
    }

    /**
     * Move a whole transaction's tags onto its new lines (Z6), as chosen:
     * by tag id, the line positions that take it. Tags on no line are taken
     * off ("split"); the moved year stays.
     *
     * @param  Collection<int, TaxTagLink>  $whole
     * @param  array<int, list<int>>|null  $choice  tag id => line positions; null: every line
     */
    public function spreadToLines(Transaction $transaction, Collection $whole, ?array $choice, string $batch): void
    {
        $lines = TransactionSplit::query()->where('transaction_id', $transaction->id)->orderBy('position')->get();

        foreach ($whole as $link) {
            $positions = $choice === null ? $lines->pluck('position')->all() : ($choice[$link->tax_tag_id] ?? []);
            $tag = $link->tag;
            $year = $link->tax_year;
            $reason = $link->moved_reason;
            $this->takeOff($link, 'split', $batch);

            foreach ($lines as $line) {
                if (in_array($line->position, $positions, true)) {
                    $new = $this->put($line, $tag, TaxTagLink::BY_YOU, batch: $batch);
                    $new?->update(['tax_year' => $year, 'moved_reason' => $reason]);
                }
            }
        }
    }

    /**
     * When a split is undone: the tags every line shared go on the whole, if
     * the person keeps them (ticked by default); the rest are taken off.
     *
     * @param  Collection<int, TaxTagLink>  $lineLinks  the tags on the lines, as they were
     * @param  int  $lines  how many lines the transaction has: a line with no tag shares none
     * @return list<int> the tag ids every line shared
     */
    public static function shared(Collection $lineLinks, int $lines): array
    {
        $byLine = $lineLinks->groupBy('transaction_split_id');

        if ($byLine->isEmpty() || $byLine->count() < $lines) {
            return [];
        }

        $shared = null;

        foreach ($byLine as $links) {
            $ids = $links->pluck('tax_tag_id')->all();
            $shared = $shared === null ? $ids : array_values(array_intersect($shared, $ids));
        }

        return $shared ?? [];
    }

    /** A transfer takes no tag: Keep takes them off when a transaction becomes one. */
    public function clearForTransfer(Transaction $transaction, string $batch): void
    {
        foreach (TaxTagLink::query()->where('transaction_id', $transaction->id)->get() as $link) {
            $this->takeOff($link, 'transfer', $batch);
        }
    }

    /**
     * The tags on a transaction, for its history when it is deleted: names,
     * with the line they were on.
     *
     * @return list<string>
     */
    public function namesFor(Transaction $transaction): array
    {
        return $this->linksOfTransaction($transaction)->map(fn (TaxTagLink $l): string => $l->tag->name.($l->line !== null ? ' (line '.$l->line->position.')' : ''))->values()->all();
    }

    // ---------------------------------------------------------------------
    // The tax year (Z5)

    /** The year a transaction's tags count in, and whether the person moved it there. */
    public function yearOf(Transaction $transaction): array
    {
        $dateYear = (int) DateOnly::parse($transaction->date)->format('Y');
        $moved = $this->linksOfTransaction($transaction)->first(fn (TaxTagLink $l): bool => $l->tax_year !== null);

        return [
            'year' => $moved?->tax_year ?? $dateYear,
            'date_year' => $dateYear,
            'moved' => $moved !== null && $moved->tax_year !== $dateYear,
            'reason' => $moved?->moved_reason,
        ];
    }

    /**
     * "Count it in": move a transaction's tags to the year before or after
     * its date's, with a reason, or back to its date's year. Keep never does
     * this by itself.
     */
    public function moveYear(Transaction $transaction, int $year, ?string $reason): void
    {
        Saving::run(function () use ($transaction, $year, $reason): void {
            $transaction->refresh();

            $links = $this->linksOfTransaction($transaction);

            if ($links->isEmpty()) {
                throw new KeepException('Only a tagged transaction counts in a tax year. Tag it first.');
            }

            $now = $this->yearOf($transaction);
            $dateYear = $now['date_year'];

            if (abs($year - $dateYear) > 1) {
                throw new KeepException(sprintf('A transaction dated in %d can count in %d, %d or %d.', $dateYear, $dateYear - 1, $dateYear, $dateYear + 1));
            }

            $reason = self::text($reason);

            if ($year !== $dateYear && $reason === null) {
                throw new KeepException('Say why it counts in '.$year.': the reason is shown wherever it is counted.');
            }

            $to = $year === $dateYear ? null : $year;
            $why = $to === null ? null : $reason;

            if ($now['year'] === $year && ($now['reason'] ?? null) === $why) {
                return;
            }

            TaxTagLink::query()->whereIn('id', $links->pluck('id'))->update(['tax_year' => $to, 'moved_reason' => $why, 'updated_at' => Clock::utc()]);

            History::record(Action::TRANSACTION_TAX_YEAR, 'transaction', $transaction->id,
                ['tax_year' => $now['year'], 'reason' => $now['moved'] ? $now['reason'] : null],
                ['tax_year' => $year, 'reason' => $why],
                ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id]);
        });
    }

    // ---------------------------------------------------------------------

    private function nameTaken(string $name, ?int $except): bool
    {
        return TaxTag::query()
            ->when($except !== null, fn ($q) => $q->where('id', '!=', $except))
            ->get(['id', 'name'])
            ->contains(fn (TaxTag $t): bool => mb_strtolower($t->name) === mb_strtolower($name));
    }

    private function checkedName(string $name, ?int $except): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($name === '') {
            throw new KeepException('Give the tag a name.');
        }

        if (mb_strlen($name) > 100) {
            throw new KeepException('A tag\'s name is at most 100 characters.');
        }

        if ($this->nameTaken($name, $except)) {
            $existing = TaxTag::query()->get(['name'])->first(fn (TaxTag $t): bool => mb_strtolower($t->name) === mb_strtolower($name));

            throw new KeepException("There is already a tag named {$existing?->name}.");
        }

        return $name;
    }

    private static function text(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}

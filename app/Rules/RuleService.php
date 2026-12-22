<?php

namespace App\Rules;

use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\Rule;
use App\Models\TaxTag;
use App\Models\TaxTagLink;
use App\Models\Transaction;
use App\Money\Money;
use App\Payees\TidyNames;
use App\Support\KeepException;
use App\Support\Saving;
use App\Taxes\TagService;
use App\Transactions\TransactionService;
use Illuminate\Support\Collection;

/**
 * Rules that learn (Keep 0.2, plan decisions V6 and V7; mockup questions
 * VM12, VM13 and VM15).
 *
 * - A rule's condition is on the bank's text or the tidy payee ("contains",
 *   "starts with" or "is", ignoring case), and optionally the account, money
 *   in or out, and an amount or a range. Its actions set the payee, the
 *   category, or mark a transfer to one of your accounts.
 * - Rules run in order; for each action the first rule that sets it wins. A
 *   rule that is turned off keeps its place and sets nothing.
 * - They act on import (applyToNew), and on the past only when you ask, after
 *   a preview (pastChanges, applyToPast), and then only on what still needs a
 *   category or still shows the bank's name.
 * - Your own choices always win: a payee or category you set is never
 *   changed by a rule.
 * - Nothing becomes a rule until you say so: offer() only works out what a
 *   rule would be after you change something by hand.
 * - Every change a rule makes is in the history, with the rule named.
 */
final class RuleService
{
    /** @var array<string, string> the bank's text => its tidy name */
    private array $tidy = [];

    public function __construct(private readonly CategoryService $categories) {}

    /** @return Collection<int, Rule> every rule, in order */
    public function all(): Collection
    {
        return Rule::query()->with(['account', 'category.group', 'transferAccount', 'tag'])->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Add a rule at the end of the list.
     *
     * @param  array<string, mixed>  $values  see fill()
     */
    public function add(array $values): Rule
    {
        return Saving::run(function () use ($values): Rule {
            $rule = new Rule;
            $this->fill($rule, $values);
            $rule->position = (int) Rule::query()->max('position') + 1;
            $rule->save();

            History::record(Action::RULE_ADDED, 'rule', $rule->id, null, $rule->snapshot());

            return $rule;
        });
    }

    /** @param  array<string, mixed>  $values  see fill() */
    public function update(Rule $rule, array $values): Rule
    {
        return Saving::run(function () use ($rule, $values): Rule {
            $rule->refresh();

            $before = $rule->snapshot();
            $this->fill($rule, $values);
            $rule->save();
            $after = $rule->snapshot();
            $changed = array_keys(array_filter($after, static fn ($v, $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                History::record(Action::RULE_EDITED, 'rule', $rule->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }

            return $rule;
        });
    }

    /** Move a rule one place up (earlier) or down (later). */
    public function move(Rule $rule, string $direction): void
    {
        Saving::run(function () use ($rule, $direction): void {
            $this->renumber();
            $rule->refresh();
            $neighbour = Rule::query()
                ->where('position', $direction === 'up' ? $rule->position - 1 : $rule->position + 1)
                ->first();

            if ($neighbour === null) {
                return;
            }

            [$rule->position, $neighbour->position] = [$neighbour->position, $rule->position];
            $rule->save();
            $neighbour->save();

            History::record(Action::RULE_MOVED, 'rule', $rule->id, ['position' => $neighbour->position], ['position' => $rule->position]);
        });
    }

    public function setEnabled(Rule $rule, bool $enabled): Rule
    {
        return Saving::run(function () use ($rule, $enabled): Rule {
            $rule->refresh();

            if ($rule->enabled === $enabled) {
                return $rule;
            }

            $rule->enabled = $enabled;
            $rule->save();
            History::record($enabled ? Action::RULE_TURNED_ON : Action::RULE_TURNED_OFF, 'rule', $rule->id, null, ['name' => $rule->name]);

            return $rule;
        });
    }

    /** Delete a rule. What it set stays as it is. */
    public function delete(Rule $rule): void
    {
        Saving::run(function () use ($rule): void {
            $rule->refresh();

            $before = $rule->snapshot();
            $id = $rule->id;
            $rule->delete();
            $this->renumber();
            History::record(Action::RULE_DELETED, 'rule', $id, $before, null);
        });
    }

    // ---------------------------------------------------------------------
    // Matching

    /** Whether a rule's condition holds for a transaction or a row. */
    public function matches(Rule $rule, RuleSubject $subject): bool
    {
        // A transfer takes no payee or category from a rule; only a transfer rule looks at one.
        if ($subject->isTransfer && ! $rule->setsTransfer()) {
            return false;
        }

        if ($rule->account_id !== null && $rule->account_id !== $subject->accountId) {
            return false;
        }

        if ($rule->direction === 'out' && ! $subject->amount->isNegative()) {
            return false;
        }

        if ($rule->direction === 'in' && ! $subject->amount->isPositive()) {
            return false;
        }

        $size = abs($subject->amount->minor());

        if (($rule->amount_min_minor !== null && $size < $rule->amount_min_minor) || ($rule->amount_max_minor !== null && $size > $rule->amount_max_minor)) {
            return false;
        }

        $text = $rule->match_field === Rule::BANK ? $subject->bankText : $subject->payee;

        if ($text === null || $text === '') {
            return false;
        }

        $text = mb_strtolower($text);
        $want = mb_strtolower(trim($rule->match_text));

        return match ($rule->match_op) {
            Rule::IS => $text === $want,
            Rule::STARTS_WITH => str_starts_with($text, $want),
            default => str_contains($text, $want),
        };
    }

    /**
     * What the rules that are on set for a transaction or a row: for each
     * action, the first rule in order that sets it. A transfer leaves no
     * category to set.
     *
     * @param  Collection<int, Rule>|null  $rules  the rules in order (all of them by default)
     */
    public function decide(RuleSubject $subject, ?Collection $rules = null): RuleDecision
    {
        $payee = null;
        $category = null;
        $transfer = null;

        foreach ($rules ?? $this->all() as $rule) {
            if (! $rule->enabled || ! $this->matches($rule, $subject)) {
                continue;
            }

            if ($payee === null && $rule->setsPayee()) {
                $payee = $rule;
            }

            if ($transfer === null && $rule->setsTransfer() && $rule->set_transfer_account_id !== $subject->accountId) {
                $transfer = $rule;
            }

            if ($category === null && $rule->setsCategory()) {
                $category = $rule;
            }
        }

        return new RuleDecision($payee, $transfer === null ? $category : null, $transfer);
    }

    /**
     * A newly imported transaction through the rules: its payee and category
     * set as they say, recorded in the history with the rule named. A transfer
     * a rule asks for is returned for the import to make once every row is in.
     *
     * @param  Collection<int, Rule>|null  $rules
     */
    public function applyToNew(Transaction $transaction, ?Collection $rules = null): RuleDecision
    {
        $decision = $this->decide(RuleSubject::of($transaction), $rules);

        if ($decision->isEmpty()) {
            return $decision;
        }

        $this->set($transaction, $decision, payee: true, category: true);

        return $decision;
    }

    /**
     * What applying the rules to the past would change: transactions that
     * still need a category, or still show the bank's name (or its tidy
     * name), that a rule matches. A transfer is never made here.
     *
     * @return list<array{transaction: Transaction, decision: RuleDecision, payee: bool, category: bool}>
     */
    public function pastChanges(?Rule $only = null): array
    {
        $rules = $only === null ? $this->all() : new Collection([$only->loadMissing(['category.group'])]);
        $changes = [];

        if ($rules->filter(fn (Rule $r): bool => $r->enabled || $only !== null)->isEmpty()) {
            return [];
        }

        $candidates = Transaction::query()
            ->whereNull('transfer_peer_id')
            ->whereNotNull('bank_text')
            ->whereIn('account_id', Account::query()->active()->select('id'))
            ->whereDoesntHave('splits')
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        foreach ($candidates as $transaction) {
            $subject = new RuleSubject($transaction->bank_text, $this->tidyOf($transaction->bank_text), $transaction->account_id, $transaction->amount());
            $decision = $only === null
                ? $this->decide($subject, $rules)
                : ($this->matches($only, $subject) ? new RuleDecision($only->setsPayee() ? $only : null, $only->setsCategory() ? $only : null) : new RuleDecision);

            $payee = $decision->payee !== null
                && in_array($transaction->payeeSetBy(), [Transaction::BY_BANK, Transaction::BY_TIDY], true)
                && $transaction->payee !== $decision->payee->set_payee;
            $category = $decision->category !== null && $transaction->category_id === null;

            if ($payee || $category) {
                $changes[] = ['transaction' => $transaction, 'decision' => $decision, 'payee' => $payee, 'category' => $category];
            }
        }

        return $changes;
    }

    /**
     * Apply the rules (or one rule) to the past, as pastChanges() previews,
     * and (Keep 0.6) the tags they add, as TagService::rulePast() previews.
     *
     * @return array{changed: int, names: int, categories: int, tags: int}
     */
    public function applyToPast(?Rule $only = null): array
    {
        return Saving::run(function () use ($only): array {
            $only?->refresh();

            $batch = History::batch();
            $names = 0;
            $categories = 0;
            $changes = $this->pastChanges($only);
            $tagChanges = app(TagService::class)->rulePast($only);
            $touched = [];

            foreach ($changes as $change) {
                $this->set($change['transaction'], $change['decision'], $change['payee'], $change['category'], $batch);
                $names += $change['payee'] ? 1 : 0;
                $categories += $change['category'] ? 1 : 0;
                $touched[$change['transaction']->id] = true;
            }

            $tags = 0;

            foreach ($tagChanges as $change) {
                if (app(TagService::class)->put($change['transaction'], $change['tag'], TaxTagLink::BY_RULE, $change['rule'], batch: $batch) !== null) {
                    $tags++;
                    $touched[$change['transaction']->id] = true;
                }
            }

            if ($only !== null) {
                History::record(Action::RULE_APPLIED_TO_PAST, 'rule', $only->id, null, ['changed' => count($touched), 'names' => $names, 'categories' => $categories, 'tags' => $tags], ['batch' => $batch]);
            }

            return ['changed' => count($touched), 'names' => $names, 'categories' => $categories, 'tags' => $tags];
        });
    }

    /**
     * How many transactions each rule set in the last months (the Rules
     * page: "Set 12 transactions in the last 12 months").
     *
     * @return array<int, int> rule id => count
     */
    public function counts(string $since): array
    {
        $counts = [];

        $rows = Transaction::query()
            ->where('date', '>=', $since)
            ->where(fn ($q) => $q->whereNotNull('payee_rule_id')->orWhereNotNull('category_rule_id')->orWhereNotNull('transfer_rule_id'))
            ->get(['id', 'payee_rule_id', 'category_rule_id', 'transfer_rule_id']);

        foreach ($rows as $row) {
            foreach (array_unique(array_filter([$row->payee_rule_id, $row->category_rule_id, $row->transfer_rule_id])) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    // ---------------------------------------------------------------------
    // The offer after a change by hand (VM12)

    /**
     * The rule Keep offers after you rename a payee or choose a category by
     * hand: "Do this for every Sightglass Coffee?", with how many others
     * match and what they still need. Null when there is nothing to offer: no
     * bank text, nothing set, or a rule that already does it.
     *
     * @return array{text: string, field: string, payee: string|null, category: Category|null, others: list<Transaction>, need_category: int, bank_named: int, first: string|null}|null
     */
    public function offer(Transaction $transaction, bool $payeeChanged, bool $categoryChanged): ?array
    {
        if ($transaction->bank_text === null || $transaction->isTransfer() || (! $payeeChanged && ! $categoryChanged)) {
            return null;
        }

        $tidy = $this->tidyOf($transaction->bank_text);
        $field = $tidy !== '' ? Rule::PAYEE : Rule::BANK;
        $text = $tidy !== '' ? $tidy : $transaction->bank_text;
        $payee = $payeeChanged && $transaction->payee !== $text ? $transaction->payee : null;
        $category = $categoryChanged && $transaction->category_id !== null ? Category::query()->with('group')->find($transaction->category_id) : null;

        if ($payee === null && $category === null) {
            return null;
        }

        // A rule that already sets the same for the same text: nothing to offer.
        foreach ($this->all() as $rule) {
            if ($rule->enabled && $rule->match_field === $field && $rule->match_op === Rule::IS && mb_strtolower($rule->match_text) === mb_strtolower($text)
                && ($payee === null || $rule->set_payee === $payee) && ($category === null || $rule->set_category_id === $category->id)) {
                return null;
            }
        }

        $probe = new Rule(['match_field' => $field, 'match_op' => Rule::IS, 'match_text' => $text, 'enabled' => true]);
        $others = [];

        foreach ($this->sameText($text, $transaction->id) as $other) {
            if ($this->matches($probe, new RuleSubject($other->bank_text, $this->tidyOf((string) $other->bank_text), $other->account_id, $other->amount()))) {
                $others[] = $other;
            }
        }

        return [
            'text' => $text,
            'field' => $field,
            'payee' => $payee,
            'category' => $category,
            'others' => $others,
            'need_category' => count(array_filter($others, static fn (Transaction $t): bool => $t->category_id === null)),
            'bank_named' => count(array_filter($others, static fn (Transaction $t): bool => in_array($t->payeeSetBy(), [Transaction::BY_BANK, Transaction::BY_TIDY], true))),
            'first' => $others === [] ? null : $others[0]->date->format('Y-m-d'),
        ];
    }

    // ---------------------------------------------------------------------

    /** The tidy name of a bank text, worked out once per text. */
    public function tidyOf(string $bankText): string
    {
        return $this->tidy[$bankText] ??= TidyNames::tidy($bankText);
    }

    /**
     * Set what a decision says on a transaction, and record it with the rule
     * named. Never over a payee or category you set.
     */
    private function set(Transaction $transaction, RuleDecision $decision, bool $payee, bool $category, ?string $batch = null): void
    {
        $before = TransactionService::described($transaction);
        $rules = [];

        if ($payee && $decision->payee !== null && $transaction->payeeSetBy() !== Transaction::BY_YOU) {
            $transaction->payee = TransactionService::payee((string) $decision->payee->set_payee);
            $transaction->payee_source = Transaction::BY_RULE;
            $transaction->payee_rule_id = $decision->payee->id;
            $rules['payee'] = $decision->payee->name;
        }

        if ($category && $decision->category !== null && $transaction->category_id === null && ! $transaction->isTransfer()) {
            $chosen = Category::query()->find($decision->category->set_category_id);

            if ($chosen !== null && ! $chosen->isRetired()) {
                $transaction->category_id = $chosen->id;
                $transaction->category_source = Transaction::BY_RULE;
                $transaction->category_rule_id = $decision->category->id;
                $rules['category'] = $decision->category->name;
            }
        }

        if (! $transaction->isDirty()) {
            return;
        }

        $transaction->save();
        $after = TransactionService::described($transaction);
        $changed = array_keys(array_filter($after, static fn ($v, $k): bool => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));

        History::record(
            Action::TRANSACTION_BY_RULE,
            'transaction',
            $transaction->id,
            array_intersect_key($before, array_flip($changed)),
            array_intersect_key($after, array_flip($changed)) + ['rules' => $rules],
            ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch],
        );
    }

    /**
     * Other transactions whose bank text could tidy to this text, for the offer.
     *
     * @return Collection<int, Transaction>
     */
    private function sameText(string $text, int $except): Collection
    {
        $first = mb_strtoupper((string) strtok($text, ' /*'));

        return Transaction::query()
            ->whereNull('transfer_peer_id')
            ->whereNotNull('bank_text')
            ->where('id', '!=', $except)
            ->whereIn('account_id', Account::query()->active()->select('id'))
            ->whereRaw('upper(bank_text) like ?', ['%'.$first.'%'])
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Read a rule's fields, checked.
     *
     * @param  array{name?: string, match_field?: string, match_op?: string, match_text?: string, account_id?: int|null, direction?: string|null, amount_min?: Money|null, amount_max?: Money|null, set_payee?: string|null, set_category_id?: int|null, set_transfer_account_id?: int|null, enabled?: bool}  $values
     */
    private function fill(Rule $rule, array $values): void
    {
        $field = $values['match_field'] ?? $rule->match_field ?? Rule::PAYEE;
        $op = $values['match_op'] ?? $rule->match_op ?? Rule::IS;
        $text = trim((string) ($values['match_text'] ?? $rule->match_text ?? ''));

        if (! in_array($field, [Rule::BANK, Rule::PAYEE], true) || ! in_array($op, [Rule::CONTAINS, Rule::STARTS_WITH, Rule::IS], true)) {
            throw new KeepException('Choose what the rule looks at, and how.');
        }

        if ($text === '') {
            throw new KeepException('Enter the text the rule looks for.');
        }

        $direction = array_key_exists('direction', $values) ? $values['direction'] : $rule->direction;
        $direction = in_array($direction, ['in', 'out'], true) ? $direction : null;
        $min = array_key_exists('amount_min', $values) ? $values['amount_min'] : ($rule->amount_min_minor === null ? null : Money::ofMinor($rule->amount_min_minor));
        $max = array_key_exists('amount_max', $values) ? $values['amount_max'] : ($rule->amount_max_minor === null ? null : Money::ofMinor($rule->amount_max_minor));

        if ($min !== null && $max !== null && $min->abs()->compareTo($max->abs()) > 0) {
            throw new KeepException('The smallest amount is more than the largest. Swap them, or leave one empty.');
        }

        $accountId = array_key_exists('account_id', $values) ? $values['account_id'] : $rule->account_id;
        $payee = array_key_exists('set_payee', $values) ? trim((string) $values['set_payee']) : (string) $rule->set_payee;
        $categoryId = array_key_exists('set_category_id', $values) ? $values['set_category_id'] : $rule->set_category_id;
        $transferId = array_key_exists('set_transfer_account_id', $values) ? $values['set_transfer_account_id'] : $rule->set_transfer_account_id;

        if ($categoryId !== null && $categoryId !== $rule->getOriginal('set_category_id')) {
            $this->categories->forNewUse($categoryId);
        }

        if ($transferId !== null) {
            $categoryId = null;

            if ($accountId !== null && $transferId === $accountId) {
                throw new KeepException('A transfer goes to another account than the one the rule looks in.');
            }

            Account::query()->findOrFail($transferId);
        }

        // Keep 0.6 (Z4): the fourth action, "add a tag". A transfer takes no tag.
        $tagId = array_key_exists('tax_tag_id', $values) ? $values['tax_tag_id'] : $rule->tax_tag_id;

        if ($transferId !== null) {
            $tagId = null;
        }

        if ($tagId !== null && $tagId !== $rule->getOriginal('tax_tag_id')) {
            $tag = TaxTag::query()->findOrFail($tagId);

            if ($tag->isRetired()) {
                throw new KeepException("{$tag->name} is retired: bring it back on Taxes › Tags to use it again.");
            }
        }

        if ($payee === '' && $categoryId === null && $transferId === null && $tagId === null) {
            throw new KeepException('Choose what the rule sets: the payee, the category, a tag, or a transfer.');
        }

        $name = trim((string) ($values['name'] ?? $rule->name ?? ''));

        $rule->fill([
            'name' => mb_substr($name !== '' ? $name : $text, 0, 100),
            'enabled' => (bool) ($values['enabled'] ?? $rule->enabled ?? true),
            'match_field' => $field,
            'match_op' => $op,
            'match_text' => mb_substr($text, 0, 255),
            'account_id' => $accountId,
            'direction' => $direction,
            'amount_min_minor' => $min?->abs()->minor(),
            'amount_max_minor' => $max?->abs()->minor(),
            'set_payee' => $payee === '' ? null : mb_substr($payee, 0, 255),
            'set_category_id' => $categoryId,
            'set_transfer_account_id' => $transferId,
            'tax_tag_id' => $tagId,
        ]);
    }

    /** Positions 1, 2, 3... in the current order. */
    private function renumber(): void
    {
        foreach (Rule::query()->orderBy('position')->orderBy('id')->get() as $i => $rule) {
            if ($rule->position !== $i + 1) {
                $rule->position = $i + 1;
                $rule->save();
            }
        }
    }
}

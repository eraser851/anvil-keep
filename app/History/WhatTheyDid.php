<?php

namespace App\History;

use Anvil\Core\Clock;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Goal;
use App\Models\HistoryEntry;
use App\Models\HouseholdPerson;
use App\Models\Import;
use App\Models\PlannedItem;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\Security;
use App\Models\TaxDocument;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Models\User;
use App\Money\Money;
use App\Support\Month;
use App\Support\Show;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * "What they did" (Keep 0.7, plan section B, H8; mockup person-activity): one
 * person's history by day, newest first, for the owner to read.
 *
 * It holds what the person did, and what was done to them: added, given
 * another role or a new code, turned off, on again or removed (by whom), and
 * a failed sign-in under their name (by someone not signed in). A change Keep
 * made by itself while they worked names what started it: "By the rule
 * “Groceries”, during Luis Moreno's import".
 *
 * What one action did to many rows is one line: an import is the file and its
 * counts, not a line per row, and so is an import undone, a category given to
 * many transactions at once, or a rule run on past ones.
 *
 * Every value from the database is escaped before it is put in a sentence.
 */
final class WhatTheyDid
{
    /** About this many entries to a page, and then the rest of its last day. */
    private const PER_PAGE = 300;

    /** What Keep did to rows because of a file or a rule: said once, by that action's own entry. */
    private const HEADLINES = [Action::IMPORT_COMMITTED, Action::IMPORT_UNDONE, Action::ACTIVITY_FILE_IMPORTED, Action::ACTIVITY_FILE_UNDONE, Action::RULE_APPLIED_TO_PAST];

    /** Sentences of App\History\Describe that don't say what they are about: here its name comes first. */
    private const ABOUT = [
        Action::TRANSACTION_EDITED, Action::TRANSACTION_BY_RULE, Action::TRANSACTION_DELETED, Action::TRANSACTION_SPLIT, Action::TRANSACTION_UNSPLIT,
        Action::TRANSACTION_UNMATCHED, Action::TRANSACTION_TAX_YEAR, Action::TRANSACTION_PAYMENT_LINKED, Action::TRANSACTION_PAYMENT_UNLINKED,
        Action::TRANSFER_LINKED, Action::TRANSFER_UNLINKED,
        Action::RECONCILIATION_STARTED, Action::RECONCILIATION_EDITED, Action::RECONCILIATION_TICKED, Action::RECONCILIATION_ADDED,
        Action::RECONCILIATION_FINISHED, Action::RECONCILIATION_DISCARDED, Action::RECONCILIATION_REOPENED, Action::RECONCILIATION_CHANGED,
        Action::TAX_TAG_EDITED, Action::TAX_PAYMENT_EDITED, Action::TAX_PAYMENT_UNLINKED, Action::TAX_ITEM_EDITED, Action::TAX_DOCUMENT_EDITED,
        Action::ACTIVITY_EDITED, Action::LOTS_CHOSEN,
        Action::SECURITY_EDITED, Action::PRICE_ADDED, Action::PRICE_CHANGED, Action::PRICE_REMOVED, Action::PRICES_IMPORTED,
    ];

    /** @var array<int, Transaction> by id, with their accounts */
    private array $transactions = [];

    /** @var array<int, string> by id */
    private array $accounts = [];

    private function __construct(private readonly User $person) {}

    /**
     * One page of a person's history.
     *
     * @param  string|null  $before  a day (2026-12-02): only what came before it
     * @return array{days: array<string, list<HtmlString>>, earlier: string|null} the days as 2026-12-16, newest first; earlier: the day to ask for next, or null at the end
     */
    public static function of(HouseholdPerson $person, ?string $before = null): array
    {
        return (new self($person->user))->page($before);
    }

    /** @return array{days: array<string, list<HtmlString>>, earlier: string|null} */
    private function page(?string $before): array
    {
        $newest = $this->entries()->when($before !== null, static fn (Builder $q) => $q->where('happened_at', '<', self::startOf((string) $before)));
        $entries = (clone $newest)->limit(self::PER_PAGE)->get();

        if ($entries->isEmpty()) {
            return ['days' => [], 'earlier' => null];
        }

        // Whole days only: the last one is read to its start.
        $last = Clock::local($entries->last()->happened_at)->format('Y-m-d');
        $start = self::startOf($last);

        if ($entries->count() === self::PER_PAGE) {
            $entries = (clone $newest)->where('happened_at', '>=', $start)->get();
        }

        return ['days' => $this->days($entries), 'earlier' => $this->entries()->where('happened_at', '<', $start)->exists() ? $last : null];
    }

    /** @return Builder<HistoryEntry> newest first; a row an import added is in the import's own entry */
    private function entries(): Builder
    {
        $id = $this->person->id;

        return HistoryEntry::query()
            ->where(static fn (Builder $q) => $q->where('user_id', $id)->orWhere(static fn (Builder $about) => $about->where('subject_type', 'person')->where('subject_id', $id)))
            ->whereNotIn('action', [Action::TRANSACTION_IMPORTED, Action::TRANSACTION_MATCHED])
            ->orderByDesc('happened_at')->orderByDesc('id');
    }

    /**
     * @param  Collection<int, HistoryEntry>  $entries
     * @return array<string, list<HtmlString>>
     */
    private function days(Collection $entries): array
    {
        $this->accounts = Account::query()->pluck('name', 'id')->all();
        $this->transactions = Transaction::query()->whereKey($entries->where('subject_type', 'transaction')->pluck('subject_id')->filter()->unique()->values())->get()->keyBy('id')->all();
        $days = [];

        foreach ($this->lines($entries) as [$when, $html]) {
            $days[Clock::local($when)->format('Y-m-d')][] = new HtmlString($html);
        }

        // The days are newest first; within one, what happened first comes first (mockup person-activity).
        return array_map(static fn (array $lines): array => array_reverse($lines), $days);
    }

    /**
     * @param  Collection<int, HistoryEntry>  $entries
     * @return list<array{0: CarbonImmutable, 1: string}>
     */
    private function lines(Collection $entries): array
    {
        /** @var array<int, int> $imported import id => the id of the entry that says it was imported */
        $imported = $entries->whereIn('action', [Action::IMPORT_COMMITTED, Action::ACTIVITY_FILE_IMPORTED])->pluck('id', 'import_id')->all();
        $told = $entries->whereIn('action', self::HEADLINES)->pluck('batch')->filter()->flip()->all();
        $batches = $entries->whereNotNull('batch')->groupBy(static fn (HistoryEntry $e): string => $e->batch.$e->action);
        $said = [];
        $lines = [];

        foreach ($entries as $entry) {
            $headline = in_array($entry->action, self::HEADLINES, true);
            // Everything an import did to its rows was written before the import's own entry.
            $byImport = ! $headline && $entry->import_id !== null && $entry->id < ($imported[$entry->import_id] ?? 0);

            if (! $headline && ! $byImport && isset($told[$entry->batch])) {
                continue;
            }

            if ($byImport) {
                if ($entry->action !== Action::TRANSACTION_BY_RULE) {
                    continue;
                }

                $rules = self::rules($entry);
                $key = "rule {$entry->import_id} {$rules}";

                if (isset($said[$key])) {
                    continue;
                }

                $said[$key] = true;
                $lines[] = [$entry->happened_at, sprintf(
                    'By the rule %s, during %s\'s import: %s set',
                    $rules,
                    e($this->person->name),
                    Show::count($entries->filter(static fn (HistoryEntry $e): bool => $e->action === $entry->action && $e->import_id === $entry->import_id && $e->batch === null && self::rules($e) === $rules)->count(), 'transaction'),
                )];

                continue;
            }

            // What an investment activity did to its account's cash is said by the activity.
            if (isset($entry->new_values['investment_activity'])) {
                continue;
            }

            // Both sides of a transfer say the same: once is enough.
            if (in_array($entry->action, [Action::TRANSFER_LINKED, Action::TRANSFER_UNLINKED], true)) {
                $key = $entry->action.$entry->happened_at->getTimestamp();

                if (isset($said[$key])) {
                    continue;
                }

                $said[$key] = true;
            }

            $together = $entry->batch === null ? null : $batches[$entry->batch.$entry->action];

            if (! $headline && $together !== null && $together->count() > 1) {
                if ($entry->is($together->first())) {
                    $lines[] = [$entry->happened_at, $this->many($entry, $together)];
                }

                continue;
            }

            $lines[] = [$entry->happened_at, $this->one($entry)];
        }

        return $lines;
    }

    /**
     * "Categorized 4 transactions."
     *
     * @param  Collection<int, HistoryEntry>  $together  one action's entries, made at once
     */
    private function many(HistoryEntry $entry, Collection $together): string
    {
        $count = $together->pluck('subject_id')->unique()->count();
        $transactions = Show::count($count, 'transaction');
        $new = $entry->new_values ?? [];

        return match ($entry->action) {
            Action::TRANSACTION_EDITED => match (true) {
                ! array_key_exists('category', $new) && ! array_key_exists('category_id', $new) => (array_key_exists('payee', $new) ? 'Renamed the payee of ' : 'Changed ').$transactions,
                default => 'Categorized '.$transactions,
            },
            Action::TRANSACTION_BY_RULE => sprintf('By the rule %s, run on past transactions: %s set', self::rules($entry), $transactions),
            Action::TRANSACTION_TAGGED => sprintf('Tagged %s: %s', $transactions, e((string) ($new['tag'] ?? ''))),
            Action::TRANSACTION_UNTAGGED => sprintf('Took a tag off %s: %s', $transactions, e((string) (($entry->old_values ?? [])['tag'] ?? ''))),
            default => $this->one($entry).sprintf(' (and %s more like it, at once)', number_format($together->count() - 1)),
        };
    }

    private function one(HistoryEntry $entry): string
    {
        $own = $this->sentence($entry);

        if ($own !== null) {
            return $own;
        }

        $text = rtrim((string) Describe::entries(new Collection([$entry]))[0]['text'], '.');

        return in_array($entry->action, self::ABOUT, true) ? $this->about($entry).': '.$text : $text;
    }

    /** What this page says in words of its own, or null where the history's own sentence (Describe) says it. */
    private function sentence(HistoryEntry $entry): ?string
    {
        $old = $entry->old_values ?? [];
        $new = $entry->new_values ?? [];
        $q = static fn (mixed $value): string => '“'.e((string) $value).'”';
        $name = fn (?string $class = null, string $field = 'name'): string => $q($new[$field] ?? $old[$field] ?? $this->named($class, $entry->subject_id, $field));

        return match ($entry->action) {
            Action::PERSON_ADDED, Action::PERSON_ROLE_CHANGED, Action::PERSON_CODE_MADE, Action::PERSON_TURNED_OFF, Action::PERSON_TURNED_ON, Action::PERSON_REMOVED => $entry->subject_id === $this->person->id ? $this->happenedToThem($entry) : null,
            Action::PERSON_SIGN_IN_FAILED => 'Someone not signed in: '.(($new['typed'] ?? null) === null ? 'a sign-in failed' : 'a sign-in as '.$q($new['typed']).' failed'),

            Action::ACCOUNT_ADDED => 'Added the account '.$name(Account::class),
            Action::ACCOUNT_EDITED => $this->accountEdited($entry, $old, $new),
            Action::ACCOUNT_ARCHIVED => 'Archived the account '.$name(Account::class),
            Action::ACCOUNT_RESTORED => 'Restored the account '.$name(Account::class),
            Action::ACCOUNT_DELETED => 'Deleted the account '.$name(Account::class),
            Action::ACCOUNT_IDS_REMEMBERED => 'Matched a bank file with the account '.$name(Account::class),
            Action::ACCOUNT_IDS_FORGOTTEN => 'Forgot the bank ids of the account '.$name(Account::class),
            Action::CSV_COLUMNS_SAVED => 'Saved the CSV columns of the account '.$q($this->account($entry->subject_id)),

            Action::GROUP_ADDED => 'Added the category group '.$name(CategoryGroup::class),
            Action::GROUP_EDITED => isset($old['name'], $new['name']) ? 'Renamed the category group '.$q($old['name']).' to '.$q($new['name']) : 'Changed the category group '.$name(CategoryGroup::class),
            Action::GROUP_DELETED => 'Deleted the category group '.$name(CategoryGroup::class),
            Action::CATEGORY_ADDED => 'Added the category '.$name(Category::class),
            Action::CATEGORY_EDITED => 'Changed the category '.$name(Category::class),
            Action::CATEGORY_RETIRED => 'Retired the category '.$name(Category::class),
            Action::CATEGORY_RESTORED => 'Brought back the category '.$name(Category::class),
            Action::CATEGORY_DELETED => 'Deleted the category '.$name(Category::class),

            Action::IMPORT_COMMITTED => $this->imported($entry, $new),
            Action::IMPORT_ROW_KEPT => 'Added a row that was kept aside as a possible duplicate, from '.$this->file($entry),
            Action::IMPORT_UNDONE => sprintf('Undid the import of %s: %s removed', $this->file($entry), Show::count((int) ($new['removed'] ?? 0), 'transaction')),

            Action::TRANSACTION_ADDED => $this->added($entry, $new),
            Action::ATTACHMENT_ADDED => sprintf('Attached %s to %s', e((string) ($new['name'] ?? 'a file')), $this->transaction($entry)),
            Action::ATTACHMENT_REMOVED => sprintf('Removed the attachment %s from %s', e((string) ($old['name'] ?? 'a file')), $this->transaction($entry)),
            Action::TRANSACTION_TAGGED => sprintf('Tagged %s: %s%s', $this->transaction($entry), e((string) ($new['tag'] ?? '')), match ($new['set_by'] ?? null) {
                'rule' => ', by the rule '.$q($new['rule'] ?? ''),
                'category' => ', by its category, '.e((string) ($new['category'] ?? '')),
                default => '',
            }),
            Action::TRANSACTION_UNTAGGED => sprintf('Took the tag %s off %s', e((string) ($old['tag'] ?? '')), $this->transaction($entry)),

            Action::RULE_ADDED => 'Added the rule '.$name(Rule::class),
            Action::RULE_EDITED => 'Changed the rule '.$name(Rule::class),
            Action::RULE_MOVED => 'Moved the rule '.$name(Rule::class).' in the list',
            Action::RULE_TURNED_ON => 'Turned on the rule '.$name(Rule::class),
            Action::RULE_TURNED_OFF => 'Turned off the rule '.$name(Rule::class),
            Action::RULE_DELETED => 'Deleted the rule '.$name(Rule::class),
            Action::RULE_APPLIED_TO_PAST => sprintf('Ran the rule %s on past transactions: %s changed', $name(Rule::class), number_format((int) ($new['changed'] ?? 0))),

            Action::BUDGET_SET => sprintf('Set %s in the budget of %s', Show::count(count((array) ($new['amounts'] ?? [])), 'amount'), e(self::month($new['month'] ?? null))),
            Action::BUDGET_ROLLOVER => sprintf('Turned %s the rollover of %s', empty($new['rollover']) ? 'off' : 'on', e((string) ($new['category'] ?? 'a category'))),
            Action::BUDGET_MODE => 'Changed how the budget works',
            Action::BUDGET_MOVED => sprintf('Moved %s in the budget from %s to %s', e(self::amount($new['amount'] ?? null)), e((string) ($new['from'] ?? 'To assign')), e((string) ($new['to'] ?? ''))),

            Action::RECURRING_CONFIRMED => 'Confirmed '.$name(RecurringItem::class).' as something that repeats',
            Action::RECURRING_ADDED => 'Added '.$name(RecurringItem::class).' to the bills',
            Action::RECURRING_EDITED => 'Changed '.$name(RecurringItem::class).' in the bills',
            Action::RECURRING_CANCELLED => 'Marked '.$name(RecurringItem::class).' as cancelled',
            Action::RECURRING_DELETED => 'Deleted '.$name(RecurringItem::class).' from the bills',
            Action::RECURRING_DISMISSED => 'Dismissed '.$name(null, 'payee').' as something that repeats',
            Action::RECURRING_SKIPPED => sprintf('Skipped %s on %s', $name(RecurringItem::class), e(Show::shortDay($new['skipped'] ?? null))),
            Action::RECURRING_UNSKIPPED => sprintf('Took back the skip of %s on %s', $name(RecurringItem::class), e(Show::shortDay($old['skipped'] ?? null))),
            Action::RECURRING_PAID => sprintf('Marked %s of %s as paid', $name(RecurringItem::class), e(Show::shortDay($new['date'] ?? null))),
            Action::PLANNED_ADDED => 'Added the one-time item '.$name(PlannedItem::class),
            Action::PLANNED_EDITED => 'Changed the one-time item '.$name(PlannedItem::class),
            Action::PLANNED_LINKED => (($new['transaction_id'] ?? null) === null ? 'Unlinked the one-time item ' : 'Linked to its payment the one-time item ').$name(PlannedItem::class),
            Action::PLANNED_DELETED => 'Deleted the one-time item '.$name(PlannedItem::class),

            Action::GOAL_ADDED => 'Added the goal '.$name(Goal::class),
            Action::GOAL_EDITED => 'Changed the goal '.$name(Goal::class),
            Action::GOAL_STATUS => match ($new['status'] ?? null) {
                Goal::REACHED => 'Marked as reached the goal ',
                Goal::ARCHIVED => 'Archived the goal ',
                default => 'Made active again the goal ',
            }.$name(Goal::class),
            Action::GOAL_DELETED => 'Deleted the goal '.$name(Goal::class),
            Action::GOAL_ENTRY_ADDED => sprintf('Recorded %s for the goal %s', e(self::amount($new['amount'] ?? null)), $name(Goal::class)),
            Action::GOAL_ENTRY_DELETED => 'Deleted an entry of the goal '.$name(Goal::class),
            Action::ESSENTIALS_SAVED => sprintf('Chose the essential categories: %s', number_format(count((array) ($new['essential'] ?? [])))),
            Action::GAUGE_SETTINGS => 'Changed how the emergency fund is measured',
            Action::CASH_FLOW_ACCOUNT => sprintf('Changed the cash flow settings of %s', e($this->account($entry->subject_id))),
            Action::DEBT_TERMS_SAVED => sprintf('Saved the loan or card terms of %s', e($this->account($entry->subject_id))),
            Action::DEBT_PLAN_STARTED => 'Started the debt plan '.$name(),
            Action::DEBT_PLAN_ARCHIVED => 'Set aside the debt plan before it',

            Action::TAX_TARGET_SET => sprintf('Set the target for %s, %s', e((string) ($new['tax_year'] ?? $old['tax_year'] ?? '')), e((string) ($new['paid_to'] ?? $old['paid_to'] ?? ''))),
            Action::TAX_TARGET_REMOVED => sprintf('Took away the target for %s, %s', e((string) ($old['tax_year'] ?? '')), e((string) ($old['paid_to'] ?? ''))),
            Action::TAX_ITEM_ADDED => sprintf('Typed a gift not in money for %s: %s, %s', e((string) ($new['tax_year'] ?? '')), e((string) ($new['recipient'] ?? '')), e((string) ($new['description'] ?? ''))),

            Action::SETTING_CHANGED => ! empty($new['tidy_payees']) ? 'Turned on tidy payee names' : (array_key_exists('tidy_payees', $new) ? 'Turned off tidy payee names' : 'Changed a setting'),
            Action::SAMPLE_LOADED => 'Loaded the sample household',
            Action::SAMPLE_REMOVED => 'Removed the sample household',
            default => null,
        };
    }

    /** "Added by Dana Moreno as a member." */
    private function happenedToThem(HistoryEntry $entry): string
    {
        $by = e(Describe::entries(new Collection([$entry]))[0]['started_by']);
        $new = $entry->new_values ?? [];

        return match ($entry->action) {
            Action::PERSON_ADDED => sprintf('Added by %s as a %s', $by, e((string) ($new['role'] ?? ''))),
            Action::PERSON_ROLE_CHANGED => sprintf('Changed by %s from a %s to a %s', $by, e((string) (($entry->old_values ?? [])['role'] ?? '')), e((string) ($new['role'] ?? ''))),
            Action::PERSON_CODE_MADE => sprintf('Given a new one-time code by %s, and signed out everywhere', $by),
            Action::PERSON_TURNED_OFF => sprintf('Turned off by %s, and signed out everywhere', $by),
            Action::PERSON_TURNED_ON => sprintf('Turned on again by %s, with a new one-time code', $by),
            default => sprintf('Removed by %s, and signed out everywhere', $by),
        };
    }

    /**
     * "Imported a statement for Everyday Checking: 31 rows added, 2 kept aside
     * as possible duplicates."
     *
     * @param  array<string, mixed>  $new
     */
    private function imported(HistoryEntry $entry, array $new): string
    {
        $accounts = array_map(fn (mixed $id): string => $this->account((int) $id), array_values(array_unique((array) ($new['accounts'] ?? [])))) ?: [$this->account($entry->account_id)];
        $counts = [Show::count((int) ($new['added_count'] ?? 0), 'row').' added'];

        if ((int) ($new['matched_count'] ?? 0) > 0) {
            $counts[] = number_format((int) $new['matched_count']).' matched with ones typed by hand';
        }

        if ((int) ($new['skipped_count'] ?? 0) > 0) {
            $counts[] = number_format((int) $new['skipped_count']).' kept aside as possible '.((int) $new['skipped_count'] === 1 ? 'duplicate' : 'duplicates');
        }

        return sprintf('Imported a statement for %s: %s', e(Show::list($accounts)), implode(', ', $counts));
    }

    /** @param  array<string, mixed>  $new */
    private function added(HistoryEntry $entry, array $new): string
    {
        $where = e($this->account(isset($new['account_id']) ? (int) $new['account_id'] : $entry->account_id));

        return match (true) {
            isset($new['statement_balance']) => sprintf('Updated %s to its statement\'s balance, %s', $where, e(self::amount($new['statement_balance']))),
            ($new['source'] ?? null) === 'other_side' => sprintf('Keep added the other side of a transfer in %s, started by %s', $where, e($this->person->name)),
            default => sprintf('Added a transaction in %s: %s, %s on %s', $where, e((string) ($new['payee'] ?? 'no payee')), e(self::amount($new['amount'] ?? null)), e(Show::shortDay($new['date'] ?? null))),
        };
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function accountEdited(HistoryEntry $entry, array $old, array $new): string
    {
        $words = ['name' => 'its name', 'kind' => 'its kind', 'opening_balance' => 'its opening balance', 'opening_date' => 'its opening day', 'institution' => 'its bank', 'last_four' => 'its last four digits', 'tax_advantaged' => 'whether it is tax-advantaged', 'owner_user_id' => 'whose it is'];
        $changed = array_values(array_intersect_key($words, $new));
        $whose = '';

        if (array_key_exists('owner_user_id', $new)) {
            $name = static fn (mixed $id): string => $id === null ? 'Shared' : (string) (User::query()->whereKey($id)->value('name') ?? 'someone no longer here');
            $whose = sprintf(' (%s, now %s)', e($name($old['owner_user_id'] ?? null)), e($name($new['owner_user_id'])));
        }

        return sprintf('Changed the account “%s”%s%s', e((string) ($new['name'] ?? $this->account($entry->subject_id))), $changed === [] ? '' : ': '.e(Show::list($changed)), $whose);
    }

    /** What an entry is about, first in its line: a transaction's payee and account, a statement's account, a document's title. */
    private function about(HistoryEntry $entry): string
    {
        return match ($entry->subject_type) {
            'transaction' => $this->transaction($entry, 'A transaction'),
            'reconciliation' => Str::ucfirst(e($this->account($entry->account_id))),
            'investment_activity' => 'An investment activity in '.e($this->account($entry->account_id)),
            'security' => $this->theOne('security', Security::class, $entry, 'symbol'),
            'tax_tag' => $this->theOne('tax tag', TaxTag::class, $entry),
            'tax_document' => $this->theOne('document', TaxDocument::class, $entry, 'title'),
            'tax_payment' => 'A tax payment',
            default => 'A gift not in money',
        };
    }

    /** "a transaction in Wallet cash (Corner Bakery)": a link while the transaction is there. */
    private function transaction(HistoryEntry $entry, string $a = 'a transaction'): string
    {
        $transaction = $this->transactions[$entry->subject_id] ?? null;
        $payee = $transaction?->payee ?? ($entry->old_values ?? [])['payee'] ?? null;
        $text = $a.' in '.e($this->account($transaction?->account_id ?? $entry->account_id)).($payee === null ? '' : ' ('.e((string) $payee).')');

        return $transaction === null ? $text : '<a href="'.e(route('transactions.edit', $transaction)).'">'.$text.'</a>';
    }

    private function file(HistoryEntry $entry): string
    {
        return e((string) (Import::query()->whereKey($entry->import_id)->value('file_name') ?? 'a file'));
    }

    private function account(?int $id): string
    {
        return $id === null ? 'an account' : ($this->accounts[$id] ?? 'an account that was deleted');
    }

    /**
     * "The document Form 1098", or "A document no longer here" once it was deleted.
     *
     * @param  class-string<Model>  $class
     */
    private function theOne(string $what, string $class, HistoryEntry $entry, string $field = 'name'): string
    {
        $name = $class::query()->whereKey($entry->subject_id)->value($field);

        return $name === null ? "A {$what} no longer here" : "The {$what} ".e((string) $name);
    }

    /** @param  class-string<Model>|null  $class */
    private function named(?string $class, ?int $id, string $field = 'name'): string
    {
        $name = $class === null || $id === null ? null : $class::query()->whereKey($id)->value($field);

        return $name === null ? 'one no longer here' : (string) $name;
    }

    /** The rules an entry names, quoted: “Groceries”. */
    private static function rules(HistoryEntry $entry): string
    {
        $names = array_unique(array_map('strval', array_values((array) (($entry->new_values ?? [])['rules'] ?? []))));

        return implode(' and ', array_map(static fn (string $name): string => '“'.e($name).'”', $names));
    }

    private static function month(mixed $month): string
    {
        return is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? Month::label($month) : 'a month';
    }

    /** "−$12.00" from the plain amount the history keeps. */
    private static function amount(mixed $plain): string
    {
        try {
            return is_string($plain) && $plain !== '' ? Money::of($plain)->format() : '';
        } catch (Throwable) {
            return '';
        }
    }

    /** The first moment of a day on the household's clock, as the history keeps it. */
    private static function startOf(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day, Clock::zone())->startOfDay()->utc();
    }
}

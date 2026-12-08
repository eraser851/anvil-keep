<?php

namespace App\History;

use Anvil\Platform\Backup\BackupFormat;
use App\Attachments\AttachmentType;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\Import;
use App\Models\User;
use App\Money\Money;
use App\Support\Show;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The activity history of a transaction in plain sentences, as the edit page
 * shows it (plan decision K4): who, when, and what changed from what.
 * "Category set to Food › Groceries, with 11 other transactions at once."
 *
 * Every value from the database is escaped before it is put in a sentence.
 */
final class Describe
{
    /**
     * @param  Collection<int, HistoryEntry>  $entries  newest first
     * @return list<array{when: CarbonImmutable, who: string|null, text: HtmlString}>
     */
    public static function entries(Collection $entries): array
    {
        $names = User::query()->whereKey($entries->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $accounts = [];
        $items = [];

        $accountName = static function (?int $id) use (&$accounts): string {
            if ($id === null) {
                return 'an account';
            }

            return $accounts[$id] ??= (string) (Account::query()->whereKey($id)->value('name') ?? 'an account that was deleted');
        };

        foreach ($entries as $entry) {
            $items[] = [
                'when' => $entry->happened_at,
                'who' => $entry->user_id === null ? null : ($names[$entry->user_id] ?? 'Someone no longer here'),
                'text' => new HtmlString(implode(' ', self::sentences($entry, $accountName))),
            ];
        }

        return $items;
    }

    /**
     * @param  callable(?int): string  $accountName
     * @return list<string> HTML sentences
     */
    private static function sentences(HistoryEntry $entry, callable $accountName): array
    {
        $old = $entry->old_values ?? [];
        $new = $entry->new_values ?? [];

        return match ($entry->action) {
            Action::TRANSACTION_IMPORTED => [self::imported($new, $accountName)],
            Action::TRANSACTION_ADDED => isset($new['statement_balance']) ? [sprintf(
                'Added with <q>Update to the statement\'s balance</q> in %s: %s on %s, the difference between the statement\'s balance, %s, and Keep\'s, %s.',
                e($accountName($new['account_id'] ?? null)),
                e(self::amount($new['amount'] ?? null)),
                e(Show::day($new['date'] ?? null)),
                e(self::balance($new['statement_balance'])),
                e(self::balance($new['keep_balance'] ?? null)),
            )] : [sprintf(
                '%s in %s: %s on %s.',
                ($new['source'] ?? null) === 'other_side' ? 'Added by Keep as the other side of a transfer,' : 'Added by hand',
                e($accountName($new['account_id'] ?? null)),
                e(self::amount($new['amount'] ?? null)),
                e(Show::day($new['date'] ?? null)),
            )],
            Action::TRANSACTION_EDITED => self::edited($entry, $old, $new, $accountName),
            Action::TRANSFER_LINKED => [sprintf('Marked as a transfer with %s.', e($accountName($new['other_account_id'] ?? null)))],
            Action::TRANSFER_UNLINKED => ['Unlinked from its transfer, so it needs a category.'],
            Action::TRANSACTION_SPLIT => [self::split($old, $new)],
            Action::TRANSACTION_UNSPLIT => [($new['category'] ?? null) === null ? 'The split was undone; it needs a category.' : 'The split was undone: the whole amount is in '.e((string) $new['category']).'.'],
            Action::TRANSACTION_BY_RULE => [self::byRule($entry, $old, $new, $accountName)],
            Action::TRANSACTION_MATCHED => [sprintf('Matched with row %d of %s: it took the bank\'s text, <q>%s</q>, and its id. The payee, category and memo stayed yours.', (int) ($new['import_line'] ?? 0), self::file($new), e((string) ($new['bank_text'] ?? '')))],
            Action::TRANSACTION_UNMATCHED => [sprintf('The match with row %d of %s was undone with that import: the bank\'s text and id were taken off.', (int) ($new['import_line'] ?? 0), self::file($new))],
            Action::TRANSACTION_DELETED => isset($old['attachments']) && $old['attachments'] !== [] ? [sprintf(
                'Deleted, with %s: %s.',
                count((array) $old['attachments']) === 1 ? 'its attachment' : 'its '.count((array) $old['attachments']).' attachments',
                e(Show::list(array_map('strval', (array) $old['attachments']))),
            )] : ['Deleted.'],
            Action::ATTACHMENT_ADDED => [sprintf(
                'Attached %s (%s, %s%s).',
                e((string) ($new['name'] ?? 'a file')),
                e(AttachmentType::label((string) ($new['media_type'] ?? ''))),
                e(BackupFormat::size((int) ($new['size_bytes'] ?? 0))),
                ! empty($new['reencoded']) ? ', drawn again without its hidden data' : '',
            )],
            Action::ATTACHMENT_REMOVED => [sprintf('Removed the attachment %s.', e((string) ($old['name'] ?? 'a file')))],
            Action::RECONCILIATION_STARTED => [sprintf('Started reconciling the statement of %s, %s.', e(Show::monthDay($new['statement_date'] ?? null)), e(self::balance($new['closing_balance'] ?? null)))],
            Action::RECONCILIATION_EDITED => [sprintf('The statement was typed again: it ends on %s at %s (it was %s at %s).', e(Show::monthDay($new['statement_date'] ?? null)), e(self::balance($new['closing_balance'] ?? null)), e(Show::monthDay($old['statement_date'] ?? null)), e(self::balance($old['closing_balance'] ?? null)))],
            Action::RECONCILIATION_TICKED => [sprintf('Ticks saved on the statement of %s: %d ticked, %d unticked; %d ticked in all, a difference of %s.', e(Show::monthDay($new['statement_date'] ?? null)), count((array) ($new['ticked'] ?? [])), count((array) ($new['unticked'] ?? [])), (int) ($new['ticked_count'] ?? 0), e(self::balance($new['difference'] ?? null)))],
            Action::RECONCILIATION_ADDED => [sprintf('Added %s, %s on %s, as the statement of %s shows it, and ticked it.', e((string) ($new['payee'] ?? '')), e(self::amount($new['amount'] ?? null)), e(Show::monthDay($new['date'] ?? null)), e(Show::monthDay($new['statement_date'] ?? null)))],
            Action::RECONCILIATION_FINISHED => [sprintf('Statement of %s reconciled: %s, %s.', e(Show::monthDay($new['statement_date'] ?? null)), e(self::balance($new['closing_balance'] ?? null)), e(Show::count((int) ($new['transactions'] ?? 0), 'transaction')))],
            Action::RECONCILIATION_DISCARDED => [sprintf('Started again: the unfinished reconciliation of the statement of %s was set aside, and its %s cleared.', e(Show::monthDay($old['statement_date'] ?? null)), e(Show::count((int) ($old['ticked'] ?? 0), 'tick')))],
            Action::RECONCILIATION_REOPENED => [sprintf('Statement of %s opened to be reconciled again.', e(Show::monthDay($new['statement_date'] ?? null)))],
            Action::RECONCILIATION_CHANGED => [self::reconciledChange($new, $accountName)],
            default => [e(str_replace(['.', '_'], ' ', $entry->action)).'.'],
        };
    }

    /**
     * The file an entry names: a link to its import, or its name when the import is gone.
     *
     * @param  array<string, mixed>  $new
     */
    private static function file(array $new): string
    {
        $import = isset($new['import_id']) ? Import::query()->find($new['import_id']) : null;

        return $import === null
            ? e((string) ($new['file_name'] ?? 'a file'))
            : '<a href="'.e(route('imports.show', $import)).'">'.e($import->file_name).'</a>';
    }

    /**
     * @param  array<string, mixed>  $new
     * @param  callable(?int): string  $accountName
     */
    private static function imported(array $new, callable $accountName): string
    {
        $import = isset($new['import_id']) ? Import::query()->find($new['import_id']) : null;
        $file = $import === null
            ? e((string) ($new['file_name'] ?? 'a file'))
            : '<a href="'.e(route('imports.show', $import)).'">'.e($import->file_name).'</a>';

        return sprintf(
            'Imported from %s%s into %s: %s on %s.',
            $file,
            isset($new['import_line']) ? ' (row '.(int) $new['import_line'].')' : '',
            e($accountName($new['account_id'] ?? null)),
            e(self::amount($new['amount'] ?? null)),
            e(Show::day($new['date'] ?? null)),
        );
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  callable(?int): string  $accountName
     * @return list<string>
     */
    private static function edited(HistoryEntry $entry, array $old, array $new, callable $accountName): array
    {
        $sentences = [];
        $quote = static fn (mixed $value): string => '<q>'.e((string) $value).'</q>';

        if (array_key_exists('payee', $new)) {
            $sentences[] = sprintf('Payee changed from %s to %s.', $quote($old['payee'] ?? ''), $quote($new['payee']));
        }

        if (array_key_exists('memo', $new)) {
            $sentences[] = match (true) {
                $new['memo'] === null => 'Memo removed.',
                ($old['memo'] ?? null) === null => sprintf('Memo set to %s.', $quote($new['memo'])),
                default => sprintf('Memo changed from %s to %s.', $quote($old['memo']), $quote($new['memo'])),
            };
        }

        if (array_key_exists('category_id', $new) || array_key_exists('category', $new)) {
            $label = $new['category'] ?? null;
            $others = $entry->batch === null ? 0 : History::batchSize($entry->batch) - 1;
            $together = $others > 0 ? ', with '.Show::count($others, 'other transaction').' at once' : '';

            $sentences[] = $label === null
                ? 'Category removed'.$together.'.'
                : (($old['category'] ?? null) === null
                    ? 'Category set to '.e($label).$together.'.'
                    : 'Category changed from '.e((string) $old['category']).' to '.e($label).$together.'.');
        }

        if (array_key_exists('amount', $new)) {
            $sentences[] = sprintf('Amount changed from %s to %s.', e(self::amount($old['amount'] ?? null)), e(self::amount($new['amount'])));
        }

        if (array_key_exists('date', $new)) {
            $sentences[] = sprintf('Date changed from %s to %s.', e(Show::day($old['date'] ?? null)), e(Show::day($new['date'])));
        }

        if (array_key_exists('account_id', $new)) {
            $sentences[] = sprintf('Moved from %s to %s.', e($accountName($old['account_id'] ?? null)), e($accountName($new['account_id'])));
        }

        return $sentences === [] ? ['Changed.'] : $sentences;
    }

    /**
     * "Split into Food › Groceries $168.59 and Shopping › Household $44.99
     * (“Electric kettle”)."
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private static function split(array $old, array $new): string
    {
        $lines = (array) ($new['lines'] ?? []);
        $signs = array_unique(array_map(static fn (array $l): bool => str_starts_with((string) ($l['amount'] ?? ''), '-'), $lines));
        $same = count($signs) <= 1;
        $parts = array_map(static function (array $l) use ($same): string {
            $amount = Money::of((string) ($l['amount'] ?? '0'));

            return e((string) ($l['category'] ?? 'a line that needs a category')).' '.e($same ? $amount->abs()->format() : $amount->formatSigned())
                .(($l['memo'] ?? null) !== null ? ' (<q>'.e((string) $l['memo']).'</q>)' : '');
        }, $lines);

        $list = count($parts) <= 1 ? implode('', $parts) : implode(', ', array_slice($parts, 0, -1)).' and '.$parts[count($parts) - 1];

        return ((array) ($old['lines'] ?? []) === [] ? 'Split into ' : 'Split lines changed to ').$list.'.';
    }

    /**
     * "By the rule “Costco”: payee changed from “Costco Whse” to “Costco”.
     * Category set to Food › Groceries."
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  callable(?int): string  $accountName
     */
    private static function byRule(HistoryEntry $entry, array $old, array $new, callable $accountName): string
    {
        $rules = (array) ($new['rules'] ?? []);
        $names = array_unique(array_values($rules));
        $quote = static fn (mixed $value): string => '<q>'.e((string) $value).'</q>';
        $said = [];

        if (array_key_exists('payee', $new)) {
            $said[] = sprintf('payee changed from %s to %s', $quote($old['payee'] ?? ''), $quote($new['payee']));
        }

        if (array_key_exists('category', $new) && $new['category'] !== null) {
            $said[] = 'category set to '.e((string) $new['category']);
        }

        if (array_key_exists('other_account_id', $new)) {
            $said[] = 'marked as a transfer with '.e($accountName($new['other_account_id']));
        }

        return sprintf('By the rule %s: %s.', implode(' and ', array_map($quote, $names)), $said === [] ? 'changed' : implode('; ', $said));
    }

    /**
     * "Safeway, Sep 18: amount −$23.53 to −$32.53. Statement of Sep 20 marked
     * “Changed since”."
     *
     * @param  array<string, mixed>  $new
     * @param  callable(?int): string  $accountName
     */
    private static function reconciledChange(array $new, callable $accountName): string
    {
        $parts = [];

        foreach ((array) ($new['changes'] ?? []) as $field => [$from, $to]) {
            $parts[] = match ($field) {
                'amount' => sprintf('amount %s to %s', e(self::amount($from)), e(self::amount($to))),
                'date' => sprintf('date %s to %s', e(Show::monthDay($from)), e(Show::monthDay($to))),
                'account_id' => sprintf('moved from %s to %s', e($accountName(is_int($from) ? $from : null)), e($accountName(is_int($to) ? $to : null))),
                'deleted' => 'deleted',
                default => e((string) $field).' changed',
            };
        }

        return sprintf(
            '%s, %s: %s. Statement of %s marked <q>Changed since</q>.',
            e((string) ($new['payee'] ?? '')),
            e(Show::monthDay($new['date'] ?? null)),
            implode('; ', $parts),
            e(Show::monthDay($new['statement_date'] ?? null)),
        );
    }

    /** "$4,645.83" or "−$514.47": a balance the history keeps as a plain amount. */
    private static function balance(mixed $plain): string
    {
        if (! is_string($plain) || $plain === '') {
            return '';
        }

        try {
            return Money::of($plain)->format();
        } catch (Throwable) {
            return $plain;
        }
    }

    /** "−$213.58" from the plain amount the history keeps ("-213.58"). */
    private static function amount(mixed $plain): string
    {
        if (! is_string($plain) || $plain === '') {
            return '';
        }

        try {
            return Money::of($plain)->formatSigned();
        } catch (Throwable) {
            return $plain;
        }
    }
}

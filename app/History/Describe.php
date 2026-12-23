<?php

namespace App\History;

use Anvil\Platform\Backup\BackupFormat;
use App\Attachments\AttachmentType;
use App\Invest\ActivityKind;
use App\Invest\HoldingMethods;
use App\Invest\LotMethod;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\Import;
use App\Models\User;
use App\Money\Money;
use App\Money\Price;
use App\Support\Show;
use App\Vault\VaultUnlock;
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
     * @return list<array{when: CarbonImmutable, who: string|null, started_by: string, text: HtmlString}> started_by: the person, or what started it when nobody was signed in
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
            $who = $entry->user_id === null ? null : ($names[$entry->user_id] ?? 'Someone no longer here');
            $items[] = [
                'when' => $entry->happened_at,
                'who' => $who,
                'started_by' => $who ?? self::startedBy($entry->action),
                'text' => new HtmlString(implode(' ', self::sentences($entry, $accountName, $who))),
            ];
        }

        return $items;
    }

    /** What started an entry that no signed-in person made (Keep 0.7, H8). */
    private static function startedBy(string $action): string
    {
        return match ($action) {
            Action::PERSON_SIGN_IN_FAILED => 'Someone not signed in',
            Action::VAULT_ATTACHMENTS_ENCRYPTED => 'Keep, after an upgrade',
            Action::VAULT_RESTORED_WITHOUT_KEY => 'Keep, after a restore',
            default => 'The command line',
        };
    }

    /**
     * @param  callable(?int): string  $accountName
     * @return list<string> HTML sentences
     */
    private static function sentences(HistoryEntry $entry, callable $accountName, ?string $who): array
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
            Action::TRANSACTION_BY_RULE => [self::byRule($entry, $old, $new, $accountName, $who)],
            Action::TRANSACTION_MATCHED => [sprintf('Matched with row %d of %s: it took the bank\'s text, <q>%s</q>, and its id. The payee, category and memo stayed yours.', (int) ($new['import_line'] ?? 0), self::file($new), e((string) ($new['bank_text'] ?? '')))],
            Action::TRANSACTION_UNMATCHED => [sprintf('The match with row %d of %s was undone with that import: the bank\'s text and id were taken off.', (int) ($new['import_line'] ?? 0), self::file($new))],
            Action::TRANSACTION_DELETED => self::deleted($old),
            Action::TRANSACTION_TAGGED => [self::tagged($new)],
            Action::TRANSACTION_UNTAGGED => [self::untagged($old, $new)],
            Action::TRANSACTION_TAX_YEAR => [($new['reason'] ?? null) === null
                ? sprintf('Counts in %d again, the year of its date (it counted in %d).', (int) ($new['tax_year'] ?? 0), (int) ($old['tax_year'] ?? 0))
                : sprintf('Moved to tax year %d (it counted in %d): <q>%s</q>', (int) ($new['tax_year'] ?? 0), (int) ($old['tax_year'] ?? 0), e((string) $new['reason']))],
            Action::TAX_TAG_ADDED => [sprintf('Added the tax tag %s.', e((string) ($new['name'] ?? '')))],
            Action::TAX_TAG_EDITED => [self::changes($old, $new, ['name' => 'Name', 'purpose' => 'Purpose', 'note' => 'Note', 'position' => 'Place in the list'])],
            Action::TAX_TAG_RETIRED => [sprintf('Retired the tax tag %s: it stays on its items and in their totals.', e((string) ($new['name'] ?? '')))],
            Action::TAX_TAG_RESTORED => [sprintf('Brought back the tax tag %s.', e((string) ($new['name'] ?? '')))],
            Action::TAX_TAG_DELETED => [sprintf('Deleted the tax tag %s, which was on nothing.', e((string) ($old['name'] ?? '')))],
            Action::TAX_PAYMENT_ADDED => [self::payment($new, ($new['copied_from'] ?? null) !== null ? 'Copied from '.(int) $new['copied_from'].'\'s periods, for you to check:' : (! empty($new['from_statement']) ? 'Typed from a statement:' : 'Recorded:'))],
            Action::TAX_PAYMENT_EDITED => [self::changes(self::paymentWords($old), self::paymentWords($new), self::PAYMENT_WORDS)],
            Action::TAX_PAYMENT_REMOVED => [self::payment($old, 'Removed:')],
            Action::TAX_PAYMENT_UNLINKED => [($old['why'] ?? null) === 'line'
                ? 'The split line that paid it was deleted, so it is linked to its transaction as a whole. Its amount is unchanged.'
                : 'The transaction that paid it was deleted, so it is no longer linked. Its amount is unchanged.'],
            Action::TRANSACTION_PAYMENT_LINKED => [sprintf('Recorded as the payment %s.', e((string) ($new['payment'] ?? '')))],
            Action::TRANSACTION_PAYMENT_UNLINKED => [sprintf('No longer recorded as the payment %s.', e((string) ($old['payment'] ?? '')))],
            Action::TAX_TARGET_SET => [($old['amount'] ?? null) === null
                ? sprintf('Your target for %s, %s: %s%s.', e((string) ($new['tax_year'] ?? '')), e((string) ($new['paid_to'] ?? '')), e(self::cents($new['amount'] ?? null)), ($new['note'] ?? null) !== null ? ', <q>'.e((string) $new['note']).'</q>' : '')
                : self::changes(['amount' => self::cents($old['amount'] ?? null), 'note' => $old['note'] ?? null], ['amount' => self::cents($new['amount'] ?? null), 'note' => $new['note'] ?? null], ['amount' => 'Your target', 'note' => 'Its note'])],
            Action::TAX_TARGET_REMOVED => [sprintf('Your target for %s, %s, of %s, taken away.', e((string) ($old['tax_year'] ?? '')), e((string) ($old['paid_to'] ?? '')), e(self::cents($old['amount'] ?? null)))],
            Action::TAX_ITEM_ADDED => [sprintf('Typed by hand for %s: %s, %s on %s, at the value you stated, %s.', e((string) ($new['tax_year'] ?? '')), e((string) ($new['recipient'] ?? '')), e((string) ($new['description'] ?? '')), e(Show::shortDay($new['date'] ?? null)), e(self::cents($new['amount'] ?? null)))],
            Action::TAX_ITEM_EDITED => [self::changes(self::itemWords($old), self::itemWords($new), ['tax_year' => 'Tax year', 'tag' => 'Tag', 'date' => 'Date', 'recipient' => 'Recipient', 'description' => 'What', 'amount' => 'Value you stated', 'note' => 'Note', 'document' => 'Document'])],
            Action::TAX_ITEM_REMOVED => [sprintf('Removed: %s, %s, %s.', e((string) ($old['recipient'] ?? '')), e((string) ($old['description'] ?? '')), e(self::cents($old['amount'] ?? null)))],
            Action::TAX_DOCUMENT_ADDED => [($old['expected'] ?? false)
                ? sprintf('The file for %s came: %s, %s.', e((string) ($new['title'] ?? '')), e((string) ($new['file'] ?? 'a file')), e(BackupFormat::size((int) ($new['size'] ?? 0))))
                : sprintf('Added to the vault for %s: %s%s, %s.', e((string) ($new['tax_year'] ?? '')), e((string) ($new['title'] ?? '')), ($new['from'] ?? null) !== null ? ' from '.e((string) $new['from']) : '', ($new['file'] ?? null) !== null ? e((string) $new['file']).', '.e(BackupFormat::size((int) ($new['size'] ?? 0))) : 'waiting for its file')],
            Action::TAX_DOCUMENT_EDITED => [array_key_exists('supports', $new)
                ? (($new['supports'] ?? []) === [] ? 'It supports nothing now.' : sprintf('It supports %s.', e(Show::list(array_map('strval', (array) $new['supports'])))))
                : self::changes($old, $new, ['tax_year' => 'Tax year', 'title' => 'Title', 'kind' => 'Kind', 'from' => 'From', 'received_on' => 'Received on', 'note' => 'Note', 'file' => 'File', 'expected' => 'Waiting for its file'])],
            Action::TAX_DOCUMENTS_COPIED => [sprintf('Copied last year\'s list from %s: %s, each waiting for its file.', e((string) ($new['from_year'] ?? '')), e(Show::count((int) ($new['copied'] ?? 0), 'document')))],
            Action::TAX_DOCUMENT_REMOVED => [sprintf('Removed %s. It can be brought back for 30 days.', e((string) ($old['title'] ?? 'a document')))],
            Action::TAX_DOCUMENT_RESTORED => [sprintf('Brought back %s.', e((string) ($new['title'] ?? 'a document')))],
            Action::TAX_DOCUMENT_DELETED => [sprintf('Removed %s for good, with its file.', e((string) ($old['title'] ?? 'a document')))],
            Action::TAX_DOCUMENTS_DOWNLOADED => [sprintf('Downloaded %s for %s, decrypted, in one ZIP.', e(Show::count((int) ($new['documents'] ?? 0), 'document')), e((string) $entry->subject_id))],
            Action::VAULT_ATTACHMENTS_ENCRYPTED => [sprintf('The files attached to transactions were encrypted into the vault: %s encrypted, %s plain copies removed after each was checked.', (int) ($new['encrypted'] ?? 0), (int) ($new['removed'] ?? 0))],
            Action::VAULT_FILES_CHECKED => [sprintf('Checked the files in the vault: %s checked, %s that can\'t be opened.', e(Show::count((int) ($new['checked'] ?? 0), 'file')), count((array) ($new['problems'] ?? [])))],
            Action::VAULT_RESTORED_WITHOUT_KEY => [sprintf('Restored from a backup that didn\'t carry the vault\'s key: %s can\'t be opened with this install\'s key.', e(Show::count((int) ($new['files'] ?? 0), 'stored file')))],
            Action::VAULT_PASSPHRASE_ON => [sprintf('Turned on the documents passphrase: %s behind it.', e(Show::count((int) ($new['files'] ?? 0), 'file')))],
            Action::VAULT_PASSPHRASE_CHANGED => [($new['with'] ?? null) === 'recovery_key' ? 'Changed the documents passphrase with the recovery key.' : 'Changed the documents passphrase.'],
            Action::VAULT_PASSPHRASE_OFF => ['Turned off the documents passphrase.'],
            Action::VAULT_RECOVERY_KEY_MADE => ['Made a new recovery key for the documents. The one before it stopped working.'],
            Action::VAULT_UNLOCKED => [match ($new['with'] ?? null) {
                'recovery_key' => 'Unlocked the vault with the recovery key.',
                'turning_on' => 'The vault was left unlocked in the session that turned the passphrase on.',
                default => 'Unlocked the vault.',
            }],
            Action::VAULT_LOCKED => [match ($new['why'] ?? null) {
                VaultUnlock::IDLED => 'The vault locked after 15 minutes without use.',
                VaultUnlock::APP_LOCKED => 'The vault locked with the app lock.',
                VaultUnlock::SIGNED_OUT => 'The vault locked at sign-out.',
                VaultUnlock::PASSPHRASE_CHANGED => 'The vault locked because the passphrase was changed or turned off.',
                VaultUnlock::MAY_NOT => 'The vault locked because they may no longer open files.',
                default => 'Locked the vault.',
            }],
            Action::VAULT_UNLOCK_FAILED => [($new['with'] ?? null) === 'recovery_key' ? 'Typed a recovery key that didn\'t open the vault.' : 'Typed a passphrase that didn\'t open the vault.'],
            Action::VAULT_OLD_BACKUPS_REMOVED => [sprintf('Removed %s made before the documents passphrase was turned on.', e(Show::count((int) ($new['removed'] ?? 0), 'backup')))],
            Action::TAX_PACKAGE_MADE => [sprintf('Made the package for %s: %s%s.', e((string) $entry->subject_id), e((string) ($new['sections'] ?? '')), (int) ($new['documents'] ?? 0) > 0 ? ', with '.e(Show::count((int) $new['documents'], 'document')).' decrypted' : '')],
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
            Action::ACTIVITY_ADDED => [sprintf('Added: %s.', self::activity($new, $accountName))],
            Action::ACTIVITY_EDITED => [self::activityEdited($old, $new, $accountName)],
            Action::ACTIVITY_REMOVED => [sprintf('Removed: %s.', self::activity($old, $accountName))],
            Action::LOTS_CHOSEN => [($new['picks'] ?? []) === [] ? 'Its lots are first in, first out again.' : sprintf('Its lots were chosen: %s.', e(implode('; ', array_map(static fn (array $p): string => $p['quantity'].' from the lot of activity '.$p['origin'], (array) $new['picks']))))],
            Action::SECURITY_ADDED => [sprintf('Added the security %s, %s.', e((string) ($new['symbol'] ?? '')), e((string) ($new['name'] ?? '')))],
            Action::SECURITY_EDITED => [self::changes($old, $new, ['symbol' => 'Symbol', 'name' => 'Name', 'type' => 'Type', 'scale' => 'Decimal places', 'retired' => 'Retired'])],
            Action::SECURITY_DELETED => [sprintf('Deleted the security %s, %s.', e((string) ($old['symbol'] ?? '')), e((string) ($old['name'] ?? '')))],
            Action::SECURITY_RENAMED => [sprintf('Renamed by a symbol change: %s, %s, is now %s, %s.', e((string) ($old['symbol'] ?? '')), e((string) ($old['name'] ?? '')), e((string) ($new['symbol'] ?? '')), e((string) ($new['name'] ?? '')))],
            Action::PRICE_ADDED => [sprintf('Price typed by hand: %s on %s.', e(self::price($new['price'] ?? null)), e(Show::shortDay($new['date'] ?? null)))],
            Action::PRICE_CHANGED => [sprintf('Price changed by hand: %s on %s (it was %s on %s).', e(self::price($new['price'] ?? null)), e(Show::shortDay($new['date'] ?? null)), e(self::price($old['price'] ?? null)), e(Show::shortDay($old['date'] ?? null)))],
            Action::PRICE_REMOVED => [sprintf('Price removed: %s on %s.', e(self::price($old['price'] ?? null)), e(Show::shortDay($old['date'] ?? null)))],
            Action::PRICES_IMPORTED => [sprintf(
                'Prices from %s, %s: %s added, %s replaced (%s).',
                e((string) ($new['file_name'] ?? 'a file')),
                ($new['source'] ?? null) === 'positions_csv' ? 'a positions file' : 'a price file',
                (int) ($new['added'] ?? 0),
                (int) ($new['replaced'] ?? 0),
                e(($new['first'] ?? null) === ($new['last'] ?? null) ? Show::shortDay($new['first'] ?? null) : Show::shortDay($new['first'] ?? null).' to '.Show::shortDay($new['last'] ?? null)),
            )],
            Action::ACTIVITY_FILE_IMPORTED => [sprintf('Imported the activity file %s into %s: %s.', e((string) ($new['file_name'] ?? 'a file')), e($accountName(isset($new['account_id']) ? (int) $new['account_id'] : null)), e(Show::count((int) ($new['activities'] ?? 0), 'activity', 'activities')))],
            Action::ACTIVITY_FILE_UNDONE => [sprintf('Undid the activity file %s as a whole: %s removed%s.', e((string) ($new['file_name'] ?? 'a file')), e(Show::count((int) ($new['removed'] ?? 0), 'activity', 'activities')), (int) ($new['changed_since'] ?? 0) > 0 ? ', '.(int) $new['changed_since'].' of them changed since the import' : '')],
            Action::HOLDING_METHOD_SET => [sprintf('Sales of %s in %s now take lots by %s (it was %s).', e((string) ($new['symbol'] ?? '')), e($accountName($entry->account_id)), e(self::method($new['method'] ?? null)), e(self::method($old['method'] ?? null)))],
            Action::PERSON_SIGNED_IN => [! empty($new['with_code']) ? 'Signed in with a one-time code.' : 'Signed in.'],
            Action::PERSON_SIGNED_OUT => ['Signed out.'],
            Action::PERSON_SIGN_IN_FAILED => [($new['typed'] ?? null) === null ? 'A sign-in failed.' : sprintf('A sign-in as <q>%s</q> failed.', e((string) $new['typed']))],
            Action::PERSON_CODE_RAN_OUT => ['Used a one-time code that had run out, and was not let in.'],
            Action::PERSON_ADDED => [sprintf('Added %s as a %s, signing in as %s, with a one-time code.', e((string) ($new['name'] ?? '')), e((string) ($new['role'] ?? '')), e((string) ($new['sign_in_name'] ?? '')))],
            Action::PERSON_ROLE_CHANGED => [sprintf('Changed %s from a %s to a %s.', e((string) ($new['name'] ?? '')), e((string) ($old['role'] ?? '')), e((string) ($new['role'] ?? '')))],
            Action::PERSON_CODE_MADE => [sprintf('Made a new one-time code for %s and signed them out everywhere.', e((string) ($new['name'] ?? '')))],
            Action::PERSON_PASSWORD_CHOSEN => ['Chose a password in place of the one-time code.'],
            Action::PERSON_TURNED_OFF => [sprintf('Turned off %s: signed out everywhere, and no signing in.', e((string) ($new['name'] ?? '')))],
            Action::PERSON_TURNED_ON => [sprintf('Turned %s on again, with a new one-time code.', e((string) ($new['name'] ?? '')))],
            Action::PERSON_REMOVED => [sprintf('Removed %s: signed out everywhere, and no signing in. The name stays in the history.', e((string) ($new['name'] ?? '')))],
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
     * "Deleted, with its attachment receipt.pdf." and, from Keep 0.6, "Its
     * tax tags went with it: Medical and dental."
     *
     * @param  array<string, mixed>  $old
     * @return list<string>
     */
    private static function deleted(array $old): array
    {
        $files = array_map('strval', (array) ($old['attachments'] ?? []));
        $tags = array_map('strval', (array) ($old['tax_tags'] ?? []));
        $sentences = [$files === [] ? 'Deleted.' : sprintf(
            'Deleted, with %s: %s.',
            count($files) === 1 ? 'its attachment' : 'its '.count($files).' attachments',
            e(Show::list($files)),
        )];

        if ($tags !== []) {
            $sentences[] = sprintf('Its tax %s went with it: %s.', count($tags) === 1 ? 'tag' : 'tags', e(Show::list($tags)));
        }

        return $sentences;
    }

    /**
     * "Tagged Medical and dental by the rule “Walgreens is medical”." (Keep 0.6)
     *
     * @param  array<string, mixed>  $new
     */
    private static function tagged(array $new): string
    {
        $where = isset($new['line']) ? ' on line '.(int) $new['line'] : '';
        $who = match ($new['set_by'] ?? 'you') {
            'rule' => ' by the rule <q>'.e((string) ($new['rule'] ?? '')).'</q>',
            'category' => ' by its category, '.e((string) ($new['category'] ?? '')),
            default => ' by you',
        };

        return sprintf('Tagged %s%s%s.', e((string) ($new['tag'] ?? '')), $where, $who);
    }

    /**
     * "Tag Medical and dental removed by you: no rule or category adds it again." (Keep 0.6)
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private static function untagged(array $old, array $new): string
    {
        $tag = e((string) ($old['tag'] ?? ''));
        $where = isset($old['line']) ? ' from line '.(int) $old['line'] : '';

        return match ($new['why'] ?? 'you') {
            'split' => sprintf('Tag %s moved to the lines chosen when it was split.', $tag),
            'unsplit' => sprintf('Tag %s%s taken off when the split was undone.', $tag, $where),
            'transfer' => sprintf('Tag %s taken off: a transfer takes no tag.', $tag),
            'line' => sprintf('Tag %s%s taken off with its line.', $tag, $where),
            default => sprintf('Tag %s%s removed by you: no rule or category adds it again.', $tag, $where),
        };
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
    private static function byRule(HistoryEntry $entry, array $old, array $new, callable $accountName, ?string $who): string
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

        // A rule run on past transactions has a batch; one with an import and no batch ran while the file came in (Keep 0.7, H8).
        $during = $entry->import_id === null || $entry->batch !== null ? '' : ', during '.($who === null ? 'an' : e($who).'\'s').' import';

        return sprintf('By the rule %s%s: %s.', implode(' and ', array_map($quote, $names)), $during, $said === [] ? 'changed' : implode('; ', $said));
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

    /**
     * "Buy of 5.000000 QRTZ in Harborview Brokerage on Oct 2, 2026, $307.00, fee $4.95."
     *
     * @param  array<string, mixed>  $values  ActivityService::described()
     * @param  callable(?int): string  $accountName
     */
    private static function activity(array $values, callable $accountName): string
    {
        $kind = ActivityKind::tryFrom((string) ($values['kind'] ?? ''));
        $parts = [($kind?->label() ?? 'Investment activity')];

        if (isset($values['quantity'], $values['security'])) {
            $parts[0] .= ' of '.$values['quantity'].' '.$values['security'];
        } elseif (isset($values['security'])) {
            $parts[0] .= ', '.$values['security'];
        }

        $parts[0] .= ' in '.$accountName(isset($values['account_id']) ? (int) $values['account_id'] : null).' on '.Show::shortDay($values['date'] ?? null);

        foreach (['amount' => '', 'fee' => 'fee ', 'basis' => 'basis '] as $field => $label) {
            if (isset($values[$field])) {
                $parts[] = $label.self::balance($values[$field]);
            }
        }

        if (isset($values['other_quantity'], $values['other_security'])) {
            $parts[] = 'for '.$values['other_quantity'].' '.$values['other_security'];
        }

        if (isset($values['ratio'])) {
            $parts[] = str_replace(':', ' new for ', (string) $values['ratio']).' old';
        }

        if (isset($values['new_symbol'])) {
            $parts[] = 'now '.$values['new_symbol'].(isset($values['new_name']) ? ', '.$values['new_name'] : '');
        }

        if (isset($values['other_account_id'])) {
            $parts[] = ($kind === ActivityKind::TransferIn ? 'from ' : 'to ').$accountName((int) $values['other_account_id']);
        }

        return e(implode(', ', $parts));
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  callable(?int): string  $accountName
     */
    private static function activityEdited(array $old, array $new, callable $accountName): string
    {
        $words = ['account_id' => 'Account', 'date' => 'Date', 'security' => 'Security', 'quantity' => 'Quantity', 'price' => 'Price', 'amount' => 'Amount', 'fee' => 'Fee', 'basis' => 'Basis',
            'basis_unknown' => 'Basis unknown', 'acquired_on' => 'Acquired on', 'ratio' => 'Ratio', 'other_account_id' => 'Other account', 'other_security' => 'Coin got', 'other_quantity' => 'Quantity got',
            'fee_quantity' => 'Network fee', 'new_symbol' => 'New symbol', 'new_name' => 'New name', 'memo' => 'Memo', 'kind' => 'Kind'];

        foreach (['account_id', 'other_account_id'] as $field) {
            foreach ([&$old, &$new] as &$values) {
                if (isset($values[$field])) {
                    $values[$field] = $accountName((int) $values[$field]);
                }
            }
            unset($values);
        }

        foreach (['amount', 'fee', 'basis'] as $field) {
            foreach ([&$old, &$new] as &$values) {
                if (isset($values[$field])) {
                    $values[$field] = self::balance($values[$field]);
                }
            }
            unset($values);
        }

        return self::changes($old, $new, $words);
    }

    /**
     * "Quantity changed from 5.000000 to 6.000000. Memo changed from none to "gift"."
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, string>  $words
     */
    private static function changes(array $old, array $new, array $words): string
    {
        $say = static fn (mixed $value): string => $value === null || $value === '' ? 'none' : (is_bool($value) ? ($value ? 'yes' : 'no') : '"'.(string) $value.'"');
        $sentences = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
            if (($old[$field] ?? null) === ($new[$field] ?? null) || is_array($old[$field] ?? null) || is_array($new[$field] ?? null)) {
                continue;
            }

            $sentences[] = sprintf('%s changed from %s to %s.', $words[$field] ?? str_replace('_', ' ', (string) $field), $say($old[$field] ?? null), $say($new[$field] ?? null));
        }

        return $sentences === [] ? 'Saved with no change.' : e(implode(' ', $sentences));
    }

    /** "$28.62": a price the history keeps as plain text. */
    private static function price(mixed $plain): string
    {
        try {
            return is_string($plain) && $plain !== '' ? Price::of($plain)->format() : '';
        } catch (Throwable) {
            return (string) $plain;
        }
    }

    private static function method(mixed $value): string
    {
        $method = LotMethod::tryFrom((string) $value);

        return $method === null ? 'first in, first out' : HoldingMethods::words($method);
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

    /** The words for a tax payment's changed fields (Keep 0.6). */
    private const PAYMENT_WORDS = ['tax_year' => 'Tax year it is for', 'paid_to' => 'Paid to', 'kind' => 'Kind', 'period' => 'Period', 'due_on' => 'Due on', 'paid_on' => 'Paid on', 'amount' => 'Amount', 'linked' => 'Linked', 'from_statement' => 'From a statement', 'note' => 'Note', 'document' => 'Document'];

    /**
     * "Recorded: 2026, Federal, Estimated, 4th quarter, $500.00 paid on Jan 14, 2027."
     *
     * @param  array<string, mixed>  $values  a TaxPayment::snapshot()
     */
    private static function payment(array $values, string $lead): string
    {
        $words = self::paymentWords($values);
        $parts = array_filter([(string) ($values['tax_year'] ?? ''), $words['paid_to'], $words['kind'], $words['period']], static fn (?string $p): bool => $p !== null && $p !== '');
        $paid = ($values['amount'] ?? null) === null
            ? ($words['due_on'] !== null ? ', due on '.$words['due_on'].' as you typed it' : '').'; no amount or date paid yet'
            : ', '.self::cents($values['amount']).($words['paid_on'] !== null ? ' paid on '.$words['paid_on'] : '');

        return e($lead.' '.implode(', ', $parts).$paid.'.');
    }

    /**
     * A tax payment's snapshot in words, for its history.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function paymentWords(array $values): array
    {
        $kinds = ['estimated' => 'Estimated', 'extension' => 'With an extension', 'other' => 'Other'];
        $out = [];

        foreach ($values as $field => $value) {
            $out[$field] = match ($field) {
                'kind' => $kinds[(string) $value] ?? $value,
                'due_on', 'paid_on' => $value === null ? null : Show::shortDay((string) $value),
                'amount' => $value === null ? null : self::cents($value),
                default => $value,
            };
        }

        if (array_key_exists('transaction_id', $values) || array_key_exists('transaction_split_id', $values)) {
            $out['linked'] = ($values['transaction_id'] ?? null) === null ? 'not linked' : (($values['transaction_split_id'] ?? null) !== null ? 'to a split line' : 'to a transaction');
        }

        unset($out['transaction_id'], $out['transaction_split_id'], $out['copied_from']);

        return $out + ['paid_to' => null, 'kind' => null, 'period' => null, 'due_on' => null, 'paid_on' => null];
    }

    /**
     * A hand-typed item's snapshot in words, for its history.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function itemWords(array $values): array
    {
        foreach (['date' => fn ($v) => $v === null ? null : Show::shortDay((string) $v), 'amount' => fn ($v) => $v === null ? null : self::cents($v)] as $field => $say) {
            if (array_key_exists($field, $values)) {
                $values[$field] = $say($values[$field]);
            }
        }

        return $values;
    }

    /** "$500.00" from whole cents the history keeps. */
    private static function cents(mixed $minor): string
    {
        return is_int($minor) || (is_string($minor) && preg_match('/^-?\d+$/', $minor) === 1) ? Money::ofMinor($minor)->format() : '';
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

<?php

namespace App\History;

/**
 * The kinds of entry in the activity history.
 */
final class Action
{
    public const ACCOUNT_ADDED = 'account.added';

    public const ACCOUNT_EDITED = 'account.edited';

    public const ACCOUNT_ARCHIVED = 'account.archived';

    public const ACCOUNT_RESTORED = 'account.restored';

    public const ACCOUNT_DELETED = 'account.deleted';

    public const ACCOUNT_IDS_REMEMBERED = 'account.ids_remembered';

    public const ACCOUNT_IDS_FORGOTTEN = 'account.ids_forgotten';

    public const CSV_COLUMNS_SAVED = 'account.csv_columns_saved';

    public const GROUP_ADDED = 'category_group.added';

    public const GROUP_EDITED = 'category_group.edited';

    public const GROUP_DELETED = 'category_group.deleted';

    public const CATEGORY_ADDED = 'category.added';

    public const CATEGORY_EDITED = 'category.edited';

    public const CATEGORY_RETIRED = 'category.retired';

    public const CATEGORY_RESTORED = 'category.restored';

    public const CATEGORY_DELETED = 'category.deleted';

    public const TRANSACTION_ADDED = 'transaction.added';

    public const TRANSACTION_IMPORTED = 'transaction.imported';

    public const TRANSACTION_EDITED = 'transaction.edited';

    public const TRANSACTION_DELETED = 'transaction.deleted';

    public const TRANSFER_LINKED = 'transfer.linked';

    public const TRANSFER_UNLINKED = 'transfer.unlinked';

    public const IMPORT_COMMITTED = 'import.committed';

    public const IMPORT_ROW_KEPT = 'import.row_kept';

    public const IMPORT_UNDONE = 'import.undone';

    // Keep 0.2

    public const TRANSACTION_SPLIT = 'transaction.split';

    public const TRANSACTION_UNSPLIT = 'transaction.unsplit';

    /** A rule set a transaction's payee, category or transfer (the rule is named). */
    public const TRANSACTION_BY_RULE = 'transaction.by_rule';

    public const RULE_ADDED = 'rule.added';

    public const RULE_EDITED = 'rule.edited';

    public const RULE_MOVED = 'rule.moved';

    public const RULE_TURNED_ON = 'rule.turned_on';

    public const RULE_TURNED_OFF = 'rule.turned_off';

    public const RULE_DELETED = 'rule.deleted';

    public const RULE_APPLIED_TO_PAST = 'rule.applied_to_past';

    public const BUDGET_SET = 'budget.set';

    public const BUDGET_ROLLOVER = 'budget.rollover';

    public const BUDGET_MODE = 'budget.mode';

    public const BUDGET_MOVED = 'budget.moved';

    public const RECURRING_CONFIRMED = 'recurring.confirmed';

    public const RECURRING_ADDED = 'recurring.added';

    public const RECURRING_EDITED = 'recurring.edited';

    public const RECURRING_CANCELLED = 'recurring.cancelled';

    public const RECURRING_DELETED = 'recurring.deleted';

    public const RECURRING_DISMISSED = 'recurring.dismissed';

    public const SETTING_CHANGED = 'setting.changed';

    public const SAMPLE_LOADED = 'sample.loaded';

    public const SAMPLE_REMOVED = 'sample.removed';

    // Keep 0.3

    /** An imported row matched with a transaction typed by hand: it took the bank's text and id (W4). */
    public const TRANSACTION_MATCHED = 'transaction.matched';

    /** That match undone with its import. */
    public const TRANSACTION_UNMATCHED = 'transaction.unmatched';

    // Keep 0.3, reconciliation (W6): every step, on the reconciliation, with the account.

    public const RECONCILIATION_STARTED = 'reconciliation.started';

    /** The statement's end date or closing balance typed again while it is open. */
    public const RECONCILIATION_EDITED = 'reconciliation.edited';

    /** Ticks saved: which transactions were ticked and unticked. */
    public const RECONCILIATION_TICKED = 'reconciliation.ticked';

    /** A transaction the statement has and Keep didn't, typed by the person and ticked (WM5). */
    public const RECONCILIATION_ADDED = 'reconciliation.added';

    public const RECONCILIATION_FINISHED = 'reconciliation.finished';

    /** "Start again": an unfinished one set aside, its ticks cleared. */
    public const RECONCILIATION_DISCARDED = 'reconciliation.discarded';

    /** A finished one opened to be reconciled again. */
    public const RECONCILIATION_REOPENED = 'reconciliation.reopened';

    /** A reconciled transaction's amount, date or account changed, or it was deleted: "Changed since". */
    public const RECONCILIATION_CHANGED = 'reconciliation.changed';

    // Keep 0.4, goals and the emergency-fund gauge (X2 to X4).

    public const GOAL_ADDED = 'goal.added';

    public const GOAL_EDITED = 'goal.edited';

    /** Marked reached, archived or made active again: only ever by a person. */
    public const GOAL_STATUS = 'goal.status';

    public const GOAL_DELETED = 'goal.deleted';

    public const GOAL_ENTRY_ADDED = 'goal.entry_added';

    public const GOAL_ENTRY_DELETED = 'goal.entry_deleted';

    /** The essential categories saved, with the gauge's source and typed figure. */
    public const ESSENTIALS_SAVED = 'gauge.essentials_saved';

    public const GAUGE_SETTINGS = 'gauge.settings';

    // Keep 0.4, recurring additions and cash flow (X5 to X9).

    /** One expected date skipped ("Skip this one"). */
    public const RECURRING_SKIPPED = 'recurring.skipped';

    public const RECURRING_UNSKIPPED = 'recurring.unskipped';

    /** An expected date marked paid by a transaction a person chose ("It was paid"). */
    public const RECURRING_PAID = 'recurring.paid';

    public const PLANNED_ADDED = 'planned_item.added';

    public const PLANNED_EDITED = 'planned_item.edited';

    /** Linked to the transaction that paid it (done), or unlinked. */
    public const PLANNED_LINKED = 'planned_item.linked';

    public const PLANNED_DELETED = 'planned_item.deleted';

    /** An account's cash-flow switch, cushion or warning. */
    public const CASH_FLOW_ACCOUNT = 'account.cash_flow';

    // Keep 0.4, the debt planner (X10 to X13).

    /** A loan's or a card's terms typed or changed (on the account). */
    public const DEBT_TERMS_SAVED = 'account.debt_terms';

    /** A plan kept to be tracked: its start, order, extra amount, monthly amount and debts. */
    public const DEBT_PLAN_STARTED = 'debt_plan.started';

    /** A plan set aside, read-only, when another was started from today. */
    public const DEBT_PLAN_ARCHIVED = 'debt_plan.archived';

    // Keep 0.4, attachments (X15). Kept in the transaction's own history.

    /** A file attached to a transaction: its name, type, size as stored and hash. */
    public const ATTACHMENT_ADDED = 'attachment.added';

    /** A file removed from a transaction ("Remove"). */
    public const ATTACHMENT_REMOVED = 'attachment.removed';

    // Keep 0.5, investments (plan step 8). An activity's entries are on the activity, with its account.

    public const SECURITY_ADDED = 'security.added';

    public const SECURITY_EDITED = 'security.edited';

    public const SECURITY_DELETED = 'security.deleted';

    /** Its symbol (and name) changed by a symbol change being added, changed or removed. */
    public const SECURITY_RENAMED = 'security.renamed';

    /** An investment activity added: what it was, as the history keeps it. */
    public const ACTIVITY_ADDED = 'investment_activity.added';

    /** Changed: only the fields that changed, before and after. */
    public const ACTIVITY_EDITED = 'investment_activity.edited';

    public const ACTIVITY_REMOVED = 'investment_activity.removed';

    /** A sale's chosen lots set, changed or taken off (back to the holding's method). */
    public const LOTS_CHOSEN = 'investment_activity.lots_chosen';

    /** How a security's sales take lots in an account: first in, first out, chosen lots or average cost. */
    public const HOLDING_METHOD_SET = 'holding_method.set';

    // Keep 0.5, prices (plan step 9). Kept in the security's own history.

    /** A price typed by hand: the day and the price. */
    public const PRICE_ADDED = 'security.price_added';

    /** A price changed by hand: its day or its price, before and after. */
    public const PRICE_CHANGED = 'security.price_changed';

    /** A price removed by hand. */
    public const PRICE_REMOVED = 'security.price_removed';

    /** A price file or a positions file set some of its prices: the file, how many added and replaced, and the days. */
    public const PRICES_IMPORTED = 'security.prices_imported';

    // Keep 0.5, the follow-up to step 10: an activity file recorded as an import, and undone as a whole.

    /** An investment account's activity file imported: the file, the account, how many rows and activities. */
    public const ACTIVITY_FILE_IMPORTED = 'activity_import.committed';

    /** An activity file undone: how many activities went (each also has its own "removed" entry, in the same batch). */
    public const ACTIVITY_FILE_UNDONE = 'activity_import.undone';
    // Keep 0.6, tax tags (plan section A). A tag's own changes are kept on the tag; a tag put on or
    // taken off an item, and a move to another tax year, in the transaction's history (a line's, too).

    /** A tag made (by hand or from the starter list): its name, purpose and note. */
    public const TAX_TAG_ADDED = 'tax_tag.added';

    /** Renamed, its purpose, note or place in the list changed: before and after. */
    public const TAX_TAG_EDITED = 'tax_tag.edited';

    /** Retired (it stays on its items and in their totals; no new item takes it) or brought back. */
    public const TAX_TAG_RETIRED = 'tax_tag.retired';

    public const TAX_TAG_RESTORED = 'tax_tag.restored';

    /** A tag never used, deleted. */
    public const TAX_TAG_DELETED = 'tax_tag.deleted';

    /** Tags put on a transaction or on one of its lines: which, by whom (you, a rule, a category). */
    public const TRANSACTION_TAGGED = 'transaction.tagged';

    /** Tags taken off: which, and why (by you; by being split, unsplit, made a transfer). */
    public const TRANSACTION_UNTAGGED = 'transaction.untagged';

    /** "Count it in": the tax year it counts in, before and after, with the reason typed (Z5). */
    public const TRANSACTION_TAX_YEAR = 'transaction.tax_year';

    // Keep 0.6, payments and withholding (plan section C), and items typed by hand (section D).
    // A payment's, a target's and a hand-typed item's own changes are kept on them; a payment
    // linked to a transaction, or unlinked from it, is also in the transaction's history.

    /** A payment recorded, a period copied from the year before, or withholding typed from a statement. */
    public const TAX_PAYMENT_ADDED = 'tax_payment.added';

    /** Changed (a copied period recorded, too): only the fields that changed, before and after. */
    public const TAX_PAYMENT_EDITED = 'tax_payment.edited';

    public const TAX_PAYMENT_REMOVED = 'tax_payment.removed';

    /** Its transaction or line was deleted, so it is no longer linked; it stays, with its amount. */
    public const TAX_PAYMENT_UNLINKED = 'tax_payment.unlinked';

    /** On the transaction: recorded as a payment (linked), or no longer (unlinked or removed). */
    public const TRANSACTION_PAYMENT_LINKED = 'transaction.payment_linked';

    public const TRANSACTION_PAYMENT_UNLINKED = 'transaction.payment_unlinked';

    /** A target typed or changed for a tax year and a payee (Z12), or taken away. */
    public const TAX_TARGET_SET = 'tax_target.set';

    public const TAX_TARGET_REMOVED = 'tax_target.removed';

    /** A gift not in money typed by hand, at the value the person states (Z13). */
    public const TAX_ITEM_ADDED = 'tax_manual_item.added';

    public const TAX_ITEM_EDITED = 'tax_manual_item.edited';

    public const TAX_ITEM_REMOVED = 'tax_manual_item.removed';

    // Keep 0.6, the vault (plan section B, Z7 to Z9). A document's own changes are kept on it.

    /** A document added with its file, or a file added to a row copied from last year: its title, kind and file. */
    public const TAX_DOCUMENT_ADDED = 'tax_document.added';

    /** Its title, kind, sender, date received, note, tax year or links changed: before and after. */
    public const TAX_DOCUMENT_EDITED = 'tax_document.edited';

    /** Last year's list copied as rows expected this year (Z8): how many. */
    public const TAX_DOCUMENTS_COPIED = 'tax_document.copied';

    /** Moved to "Removed" (30 days), brought back from it, or deleted for good with its file. */
    public const TAX_DOCUMENT_REMOVED = 'tax_document.removed';

    public const TAX_DOCUMENT_RESTORED = 'tax_document.restored';

    public const TAX_DOCUMENT_DELETED = 'tax_document.deleted';

    /** A year's documents downloaded decrypted ("Download all documents"), or in a package with them ticked. */
    public const TAX_DOCUMENTS_DOWNLOADED = 'tax_document.downloaded';

    /** The upgrade encrypted 0.4's attachment files: how many, and how many plain files it removed. */
    public const VAULT_ATTACHMENTS_ENCRYPTED = 'vault.attachments_encrypted';

    /** A restore brought vault keys this install can't open (no key in the backup): how many files they lock. */
    public const VAULT_RESTORED_WITHOUT_KEY = 'vault.restored_without_key';

    /** Keep 0.6: "Check the files" on Taxes › Documents, with each stored file found missing, damaged or not opening. */
    public const VAULT_FILES_CHECKED = 'vault.files_checked';

    // Keep 0.7, the documents passphrase (plan section C). Never the passphrase, the recovery key or any key.

    /** Turned on by the owner: how many files are behind it. */
    public const VAULT_PASSPHRASE_ON = 'vault.passphrase_on';

    /** Changed, with the one before it or the recovery key (with). Every session's unlock ends. */
    public const VAULT_PASSPHRASE_CHANGED = 'vault.passphrase_changed';

    public const VAULT_PASSPHRASE_OFF = 'vault.passphrase_off';

    /** A new recovery key; the one before it stopped working. */
    public const VAULT_RECOVERY_KEY_MADE = 'vault.recovery_key_made';

    /** The vault unlocked in one session: with what, and how many files added while it was locked were settled. */
    public const VAULT_UNLOCKED = 'vault.unlocked';

    /** That unlock ended: why (App\Vault\VaultUnlock). A browser closed and never back leaves no line. */
    public const VAULT_LOCKED = 'vault.locked';

    /** A passphrase or recovery key that didn't open the vault, and the wait it brought. */
    public const VAULT_UNLOCK_FAILED = 'vault.unlock_failed';

    /** The backups from before the passphrase was turned on, removed from the backups folder: how many. */
    public const VAULT_OLD_BACKUPS_REMOVED = 'vault.old_backups_removed';

    // Keep 0.6, the package (plan section F).

    /** A package made for a tax year: its sections, whether the documents were in it, its manifest's SHA-256. */
    public const TAX_PACKAGE_MADE = 'tax_package.made';

    // Keep 0.7, the household's people (plan section B, H8). The subject is the person ("person", their id in users).

    /** Signed in, with a password or (with_code) a one-time code. */
    public const PERSON_SIGNED_IN = 'person.signed_in';

    public const PERSON_SIGNED_OUT = 'person.signed_out';

    /** A failed sign-in: the sign-in name typed, never the password. The subject is whose name it is, if anyone's. */
    public const PERSON_SIGN_IN_FAILED = 'person.sign_in_failed';

    /** A one-time code used after its 48 hours: nothing opened. */
    public const PERSON_CODE_RAN_OUT = 'person.code_ran_out';

    /** Added by the owner, with a one-time code: their name, sign-in name and role. */
    public const PERSON_ADDED = 'person.added';

    public const PERSON_ROLE_CHANGED = 'person.role_changed';

    /** A new one-time code, for a forgotten password. The code itself is never written anywhere. */
    public const PERSON_CODE_MADE = 'person.code_made';

    /** They chose their own password in place of the code. */
    public const PERSON_PASSWORD_CHOSEN = 'person.password_chosen';

    public const PERSON_TURNED_OFF = 'person.turned_off';

    /** Turned on again, or brought back after being removed, with a new code. */
    public const PERSON_TURNED_ON = 'person.turned_on';

    public const PERSON_REMOVED = 'person.removed';
}

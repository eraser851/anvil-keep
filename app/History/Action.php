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
}

<?php

namespace App\Imports;

/**
 * What happens to one row of an imported file.
 */
final class RowStatus
{
    /** New: it becomes a transaction. */
    public const ADDED = 'added';

    /** A possible duplicate, skipped (the default, mockup question KM9). */
    public const DUPLICATE_SKIPPED = 'duplicate_skipped';

    /** A possible duplicate you chose to keep: it becomes a transaction. */
    public const DUPLICATE_KEPT = 'duplicate_kept';

    /** Its bank id is already in Keep: the same transaction, skipped and counted (KM10). */
    public const ALREADY = 'already_in_keep';

    /** It could not be read; the reason says why. Never imported. */
    public const UNREADABLE = 'unreadable';

    /** Dated on or before the account's opening date, so the opening balance already holds it. */
    public const BEFORE_OPENING = 'before_opening';

    /** Its account was skipped, or its statement can't be imported. */
    public const ACCOUNT_SKIPPED = 'account_skipped';

    /**
     * Matched with a transaction typed by hand (Keep 0.3, plan decision W4):
     * that transaction keeps your payee, category and memo and takes the
     * bank's text and id. Nothing new is added.
     */
    public const MATCHED = 'matched';

    /** Whether a row with this status becomes a transaction. */
    public static function adds(string $status): bool
    {
        return in_array($status, [self::ADDED, self::DUPLICATE_KEPT], true);
    }

    /** Whether a row with this status is a possible duplicate. */
    public static function isPossibleDuplicate(string $status): bool
    {
        return in_array($status, [self::DUPLICATE_SKIPPED, self::DUPLICATE_KEPT], true);
    }
}

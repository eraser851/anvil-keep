<?php

namespace App\Invest;

use App\Models\Account;
use App\Models\Security;
use Illuminate\Support\Collection;

/**
 * The order the investment pages list securities and accounts in (Keep 0.5,
 * step 13), worked out in PHP so it is the same on every engine. Ordered by
 * the database, text follows the connection's collation: SQLite compares the
 * bytes (capitals before small letters, "BRKA" before "BRK_B"), MySQL and
 * MariaDB's utf8mb4_unicode_ci ignore case and accents and put punctuation
 * before letters ("BRK_B" before "BRKA", "eTrade" before "Zeta").
 *
 * - Securities: by symbol, byte by byte (symbols are capitals, digits and
 *   marks with no spaces), then by id.
 * - Accounts: by name without regard to case, then by id.
 */
final class DisplayOrder
{
    /**
     * @param  iterable<Security|object>  $securities  each with a symbol and an id
     * @return Collection<int, Security|object> an Eloquent collection stays one
     */
    public static function securities(iterable $securities): Collection
    {
        return self::collection($securities)->sort(static fn (object $a, object $b): int => [(string) $a->symbol, (int) $a->id] <=> [(string) $b->symbol, (int) $b->id])->values();
    }

    /**
     * @param  iterable<Account>  $accounts
     * @return Collection<int, Account>
     */
    public static function accounts(iterable $accounts): Collection
    {
        return self::collection($accounts)->sort(static fn (Account $a, Account $b): int => self::accountCompare($a, $b))->values();
    }

    /** A collection as given (an Eloquent one stays one), or the items as a collection. */
    private static function collection(iterable $items): Collection
    {
        return $items instanceof Collection ? $items : collect($items);
    }

    /** Two accounts by name without regard to case, then by id. */
    public static function accountCompare(Account $a, Account $b): int
    {
        return [mb_strtolower($a->name), (int) $a->id] <=> [mb_strtolower($b->name), (int) $b->id];
    }
}

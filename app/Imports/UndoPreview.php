<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\Import;
use App\Models\Transaction;
use App\Money\Money;

/**
 * What undoing an import does, with counts of what changed since it came in
 * (mockup question KM13): shown before the undo, and returned by it.
 */
final class UndoPreview
{
    /**
     * @param  list<array{account: Account, before: Money, after: Money}>  $balances  each account it changes
     * @param  int  $categorized  of its transactions, how many now have a category
     * @param  int  $renamed  how many payees were renamed
     * @param  int  $transfers  how many were marked as transfers
     * @param  list<Transaction>  $otherSidesRemoved  other sides Keep added for them, which go too
     * @param  list<Transaction>  $otherSidesUnlinked  other sides from another import or typed, which stay unlinked
     * @param  int  $deletedSince  rows it added that were deleted since, already gone
     * @param  int  $attachments  files attached to what goes (Keep 0.4), which go with it
     */
    public function __construct(
        public readonly Import $import,
        public readonly int $transactionCount,
        public readonly array $balances,
        public readonly int $categorized,
        public readonly int $renamed,
        public readonly int $transfers,
        public readonly array $otherSidesRemoved,
        public readonly array $otherSidesUnlinked,
        public readonly int $deletedSince,
        public readonly int $attachments = 0,
    ) {}

    /** The balance change for one account, or null when the undo doesn't touch it. */
    public function balanceOf(Account $account): ?array
    {
        foreach ($this->balances as $balance) {
            if ($balance['account']->id === $account->id) {
                return $balance;
            }
        }

        return null;
    }
}

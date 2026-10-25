<?php

namespace App\Imports;

use App\Imports\Ofx\OfxAccountRef;
use App\Models\Account;
use App\Money\Money;

/**
 * One account's part of an import, in the review: which account it goes into
 * and how that was decided, its rows, and the balance it leads to.
 */
final class StatementPreview
{
    /** The account was chosen with the CSV file. */
    public const CSV = 'csv';

    /** Matched by bank ids remembered from an earlier file (KM11). */
    public const REMEMBERED = 'remembered';

    /** Chosen for this import. */
    public const CHOSEN = 'chosen';

    /** A new account will be added from the file. */
    public const NEW = 'new';

    /** Skipped: none of its rows are imported. */
    public const SKIPPED = 'skipped';

    /** Not matched yet: a choice is needed. */
    public const UNMATCHED = 'unmatched';

    /**
     * @param  int  $position  order in the file, from 1
     * @param  Account|null  $account  the account, or for "new" an unsaved one with the details it will get
     * @param  list<PreviewRow>  $rows
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly int $position,
        public readonly string $match,
        public readonly ?Account $account,
        public readonly ?Account $suggestion,
        public readonly ?string $suggestionReason,
        public readonly ?OfxAccountRef $ofxAccount,
        public readonly ?string $startDate,
        public readonly ?string $endDate,
        public readonly array $rows,
        public readonly ?Money $balanceBefore,
        public readonly ?Money $balanceAfter,
        public readonly ?LedgerCheck $ledger,
        public readonly ?Money $ledgerBalance,
        public readonly ?string $ledgerDate,
        public readonly ?string $error = null,
        public readonly array $notes = [],
    ) {}

    /**
     * @return list<PreviewRow>
     */
    public function rowsWith(string ...$statuses): array
    {
        return array_values(array_filter($this->rows, static fn (PreviewRow $row): bool => in_array($row->status, $statuses, true)));
    }

    public function count(string ...$statuses): int
    {
        return count($this->rowsWith(...$statuses));
    }

    /** The change the import makes to the account's balance. */
    public function change(): Money
    {
        return Money::sum(array_map(static fn (PreviewRow $row): Money => $row->row->amount, array_filter($this->rows, static fn (PreviewRow $row): bool => $row->adds())));
    }
}

<?php

namespace App\Imports\Ofx;

use App\Imports\StatementRow;
use App\Money\Money;

/**
 * One account's statement in an OFX or QFX file.
 */
final class OfxStatement
{
    /**
     * @param  int  $position  order in the file, from 1
     * @param  list<StatementRow>  $rows
     * @param  list<string>  $notes  quirks Keep handled, in plain words
     * @param  string|null  $error  why this statement can't be imported at all
     */
    public function __construct(
        public readonly int $position,
        public readonly OfxAccountRef $account,
        public readonly ?string $currency,
        public readonly ?string $startDate,
        public readonly ?string $endDate,
        public readonly ?Money $ledgerBalance,
        public readonly ?string $ledgerDate,
        public readonly array $rows,
        public readonly array $notes = [],
        public readonly ?string $error = null,
    ) {}
}

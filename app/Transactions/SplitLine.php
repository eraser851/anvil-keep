<?php

namespace App\Transactions;

use App\Money\Money;

/**
 * One line of a split as it is asked for: a category (or none yet), a signed
 * amount (minus is money out, as the transaction's) and an optional memo.
 */
final class SplitLine
{
    public function __construct(
        public readonly ?int $categoryId,
        public readonly Money $amount,
        public readonly ?string $memo = null,
    ) {}
}

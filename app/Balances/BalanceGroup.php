<?php

namespace App\Balances;

use App\Models\Account;
use App\Money\Money;

/**
 * A group of accounts with their balances and a subtotal, such as "Credit
 * cards" on Home.
 */
final class BalanceGroup
{
    /**
     * @param  list<array{account: Account, balance: Money}>  $accounts
     */
    public function __construct(
        public readonly string $label,
        public readonly array $accounts,
        public readonly Money $total,
    ) {}
}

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
     * @param  list<array{account: Account, balance: Money, cash?: Money, holdings?: Money}>  $accounts  an investment account's balance is its cash plus its holdings (Keep 0.5)
     */
    public function __construct(
        public readonly string $label,
        public readonly array $accounts,
        public readonly Money $total,
    ) {}
}

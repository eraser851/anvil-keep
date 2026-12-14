<?php

namespace App\Balances;

use App\Money\Money;

/**
 * Home's figures (plan item 9): the accounts grouped with their balances, and
 * the four tiles.
 */
final class HomeTotals
{
    /**
     * @param  list<BalanceGroup>  $groups  checking, savings and cash; credit cards; loans; investments; other
     * @param  Money  $cash  checking, savings and cash added up
     * @param  Money  $credit  the credit cards added up (a minus amount is owed)
     * @param  Money  $own  every plus balance
     * @param  Money  $owe  every minus balance, as a plus amount
     * @param  Money  $net  what you own less what you owe
     * @param  int  $cardsOwed  how many cards have a minus balance ("Owed on 2 cards")
     * @param  int  $needCategory  how many transactions need a category
     * @param  Money  $investments  the investment accounts added up, each its cash plus its holdings' value (Keep 0.5)
     * @param  int  $investmentAccounts  how many investment accounts count on the day
     */
    public function __construct(
        public readonly array $groups,
        public readonly Money $cash,
        public readonly Money $credit,
        public readonly Money $own,
        public readonly Money $owe,
        public readonly Money $net,
        public readonly int $cardsOwed,
        public readonly int $needCategory,
        public readonly ?Money $investments = null,
        public readonly int $investmentAccounts = 0,
    ) {}
}

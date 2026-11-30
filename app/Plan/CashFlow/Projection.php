<?php

namespace App\Plan\CashFlow;

use App\Money\Money;

/**
 * Cash flow for 30, 60 or 90 days from tomorrow (Keep 0.4, plan section C):
 * each included account's projection, and all of them added up.
 */
final class Projection
{
    /**
     * @param  list<AccountProjection>  $accounts
     * @param  list<array{date: string, end: Money}>  $all  each day's end-of-day balances added up
     * @param  array{date: string, balance: Money}|null  $allLow
     */
    public function __construct(
        public readonly string $today,
        public readonly int $horizon,
        public readonly string $from,
        public readonly string $to,
        public readonly bool $everyday,
        public readonly array $accounts,
        public readonly Money $allStart,
        public readonly array $all,
        public readonly ?array $allLow,
    ) {}

    public function account(int $id): ?AccountProjection
    {
        foreach ($this->accounts as $projection) {
            if ($projection->account->id === $id) {
                return $projection;
            }
        }

        return null;
    }

    /** @return list<AccountProjection> the accounts with a warning, the earliest first */
    public function warnings(): array
    {
        $warned = array_values(array_filter($this->accounts, static fn (AccountProjection $p): bool => $p->warning !== null));
        usort($warned, static fn (AccountProjection $a, AccountProjection $b): int => [$a->warning['date'], $a->account->name] <=> [$b->warning['date'], $b->account->name]);

        return $warned;
    }
}

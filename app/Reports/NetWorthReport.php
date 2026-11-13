<?php

namespace App\Reports;

use App\Balances\Balances;
use App\Money\Money;

/**
 * Net worth over time (Keep 0.3, W8): at each month end (today for the month
 * that isn't over), every account's balance by Home's groups, archived
 * accounts up to the day they closed (W3), the total, and the change from the
 * month end before.
 */
final class NetWorthReport
{
    /**
     * @param  array<string, array{day: string, groups: array<string, Money>, net: Money, change: Money}>  $rows  by month
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?string $partial,
    ) {}

    /** @return list<string> Home's groups, in order */
    public function groups(): array
    {
        return array_keys(Balances::GROUPS);
    }
}

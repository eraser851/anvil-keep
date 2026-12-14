<?php

namespace App\Reports;

use App\Balances\Balances;
use App\Money\Money;

/**
 * Net worth over time (Keep 0.3, W8): at each month end (today for the month
 * that isn't over), every account's balance by Home's groups, archived
 * accounts up to the day they closed (W3), the total, and the change from the
 * month end before.
 *
 * Keep 0.5 (step 12): with an investment account, an Investments group, each
 * investment account at its cash plus its holdings' value at the month end.
 */
final class NetWorthReport
{
    /**
     * @param  array<string, array{day: string, groups: array<string, Money>, net: Money, change: Money}>  $rows  by month
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?string $partial,
        /** @var list<string>|null the groups shown, in Home's order; null for all of them */
        private readonly ?array $shown = null,
    ) {}

    /** @return list<string> Home's groups, in order (Investments only once there is an investment account) */
    public function groups(): array
    {
        return $this->shown ?? array_keys(Balances::GROUPS);
    }

    /** Whether the report has the Investments group. */
    public function hasInvestments(): bool
    {
        return in_array('Investments', $this->groups(), true);
    }
}

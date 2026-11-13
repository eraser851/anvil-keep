<?php

namespace App\Reports;

use App\Models\Category;
use App\Money\Money;

/**
 * Spending by category over time (Keep 0.3, W8): months across, money-out
 * categories down by group, what needs a category, and each month's total,
 * which is Spending's money out for that month. A category with nothing in
 * the range is left out.
 */
final class SpendingReport
{
    public readonly Money $needsTotal;

    public readonly Money $total;

    /**
     * @param  list<string>  $months
     * @param  list<array{name: string, rows: list<array{category: Category, cells: array<string, Money>, total: Money}>, cells: array<string, Money>, total: Money}>  $groups
     * @param  array<string, Money>  $needs  by month, what needs a category
     * @param  array<string, Money>  $totals  by month
     */
    public function __construct(
        public readonly array $months,
        public readonly ?string $partial,
        public readonly array $groups,
        public readonly array $needs,
        public readonly array $totals,
    ) {
        $this->needsTotal = Money::sum($needs);
        $this->total = Money::sum($totals);
    }

    public function isEmpty(): bool
    {
        return $this->groups === [] && $this->needsTotal->isZero();
    }
}

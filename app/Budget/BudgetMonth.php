<?php

namespace App\Budget;

use App\Models\Category;
use App\Money\Money;

/**
 * A month's budget, classic (plan decisions V1 and V2): each money-out
 * category with an amount, with group subtotals; "Not budgeted" (spending in
 * a category with no amount); what needs a category; and the money in you
 * expect against what came. A month before the first budget has actuals only.
 */
final class BudgetMonth
{
    public readonly Money $totalBudgeted;

    public readonly Money $totalAvailable;

    public readonly Money $totalSpent;

    public readonly Money $totalLeft;

    /**
     * @param  list<BudgetLine>  $lines  in category order
     * @param  list<array{category: Category, spent: Money}>  $notBudgeted
     * @param  list<array{category: Category, expected: Money, received: Money}>  $income
     * @param  list<array{category: Category, spent: Money}>  $actualsOut  every money-out category's spending (for a month with no budget)
     */
    public function __construct(
        public readonly string $month,
        public readonly bool $budgeted,
        public readonly array $lines,
        public readonly array $notBudgeted,
        public readonly Money $needsCategoryOut,
        public readonly int $needsCategoryCount,
        public readonly array $income,
        public readonly Money $totalOut,
        public readonly array $actualsOut,
    ) {
        $sum = static fn (callable $field): Money => Money::sum(array_map($field, $lines));
        $this->totalBudgeted = $sum(static fn (BudgetLine $l): Money => $l->budgeted);
        $this->totalAvailable = $sum(static fn (BudgetLine $l): Money => $l->available);
        $this->totalSpent = $sum(static fn (BudgetLine $l): Money => $l->spent);
        $this->totalLeft = $sum(static fn (BudgetLine $l): Money => $l->left);
    }

    /** What rolled in from last month, in every rollover category together. */
    public function totalCarriedIn(): Money
    {
        return $this->totalAvailable->minus($this->totalBudgeted);
    }

    /** @return list<BudgetLine> */
    public function over(): array
    {
        return array_values(array_filter($this->lines, static fn (BudgetLine $l): bool => $l->isOver()));
    }

    public function line(string $label): ?BudgetLine
    {
        foreach ($this->lines as $line) {
            if ($line->category->label() === $label) {
                return $line;
            }
        }

        return null;
    }

    /**
     * The lines by group, each group with its subtotals.
     *
     * @return list<array{name: string, lines: list<BudgetLine>, budgeted: Money, carriedIn: Money, available: Money, spent: Money, left: Money}>
     */
    public function groups(): array
    {
        $groups = [];

        foreach ($this->lines as $line) {
            $name = $line->category->group->name;
            $groups[$name] ??= ['name' => $name, 'lines' => []];
            $groups[$name]['lines'][] = $line;
        }

        return array_values(array_map(static function (array $g): array {
            $sum = static fn (callable $field): Money => Money::sum(array_map($field, $g['lines']));
            $budgeted = $sum(static fn (BudgetLine $l): Money => $l->budgeted);
            $available = $sum(static fn (BudgetLine $l): Money => $l->available);

            return $g + [
                'budgeted' => $budgeted,
                'carriedIn' => $available->minus($budgeted),
                'available' => $available,
                'spent' => $sum(static fn (BudgetLine $l): Money => $l->spent),
                'left' => $sum(static fn (BudgetLine $l): Money => $l->left),
            ];
        }, $groups));
    }
}

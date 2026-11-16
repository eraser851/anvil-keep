<?php

namespace App\Export;

use App\Budget\BudgetService;
use App\Models\Category;
use App\Support\Month;

/**
 * Budgets by month as CSV (Keep 0.3, plan decision W7; mockup export): one
 * row per budgeted category and month, from the first month with a budget to
 * this month: Month, Group, Category, Budgeted, Carried in, Spent, Left, as
 * the budget page shows them (rollover included). Written with CsvWriter.
 */
final class BudgetCsv
{
    public const HEADER = ['Month', 'Group', 'Category', 'Budgeted', 'Carried in', 'Spent', 'Left'];

    public function __construct(private readonly BudgetService $budget) {}

    /** @return array{contents: string, rows: int} */
    public function write(string $thisMonth): array
    {
        $csv = new CsvWriter(self::HEADER);
        $first = $this->budget->firstMonth();

        if ($first !== null && $first <= $thisMonth) {
            foreach ($this->budget->months($first, $thisMonth) as $month => $budget) {
                foreach ($budget->lines as $line) {
                    /** @var Category $category */
                    $category = $line->category;
                    $csv->row([
                        new Plain($month),
                        $category->group->name,
                        $category->name,
                        new Plain($line->budgeted->toPlainString()),
                        new Plain($line->carriedIn->toPlainString()),
                        new Plain($line->spent->toPlainString()),
                        new Plain($line->left->toPlainString()),
                    ]);
                }
            }
        }

        return ['contents' => $csv->contents(), 'rows' => $csv->count()];
    }

    /** This month, as Budget names it. */
    public static function thisMonth(): string
    {
        return Month::current();
    }
}

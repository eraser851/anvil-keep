<?php

namespace App\Export;

use App\Budget\BudgetService;
use App\Models\Category;

/**
 * Categories as CSV (Keep 0.3, plan decision W7; mockup export): Group, Name,
 * Money in or out, Rolls over, Retired (the day), in the order the Categories
 * page lists them. Written with CsvWriter.
 */
final class CategoryCsv
{
    public const HEADER = ['Group', 'Name', 'Money in or out', 'Rolls over', 'Retired'];

    public function __construct(private readonly BudgetService $budget) {}

    /** @return array{contents: string, rows: int} */
    public function write(): array
    {
        $csv = new CsvWriter(self::HEADER);
        $rollover = array_flip($this->budget->rolloverIds());
        $categories = Category::query()->with('group')
            ->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->orderBy('category_groups.position')->orderBy('categories.position')->orderBy('categories.id')
            ->select('categories.*')->get();

        foreach ($categories as $category) {
            $csv->row([
                $category->group->name,
                $category->name,
                $category->kind->label(),
                isset($rollover[$category->id]) ? 'Yes' : 'No',
                new Plain($category->retired_at?->format('Y-m-d') ?? ''),
            ]);
        }

        return ['contents' => $csv->contents(), 'rows' => $csv->count()];
    }
}

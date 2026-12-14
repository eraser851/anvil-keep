<?php

namespace App\Categories;

/**
 * The starter set of categories (plan decision K5), as the approved mockups
 * show it: one level of groups, each group one kind. You can rename, add and
 * retire them afterwards.
 */
final class StarterCategories
{
    /**
     * @return list<array{name: string, kind: CategoryKind, categories: list<string>}>
     */
    public static function groups(): array
    {
        return [
            // Dividends: Keep 0.5 (decision Y16), for an investment's dividends.
            ['name' => 'Income', 'kind' => CategoryKind::In, 'categories' => ['Paycheck', 'Interest', 'Dividends', 'Gifts received', 'Other income']],
            ['name' => 'Home', 'kind' => CategoryKind::Out, 'categories' => ['Rent or mortgage', 'Home improvement', 'Furniture']],
            // Interest and fees: Keep 0.4 (X13), for a loan's interest brought in from its statement.
            ['name' => 'Bills', 'kind' => CategoryKind::Out, 'categories' => ['Utilities', 'Internet', 'Phone', 'Insurance', 'Interest and fees']],
            ['name' => 'Food', 'kind' => CategoryKind::Out, 'categories' => ['Groceries', 'Dining out']],
            ['name' => 'Transportation', 'kind' => CategoryKind::Out, 'categories' => ['Fuel', 'Transit', 'Rideshare', 'Car maintenance']],
            ['name' => 'Shopping', 'kind' => CategoryKind::Out, 'categories' => ['Household', 'Clothing']],
            ['name' => 'Health', 'kind' => CategoryKind::Out, 'categories' => ['Pharmacy', 'Doctor']],
            ['name' => 'Fun', 'kind' => CategoryKind::Out, 'categories' => ['Subscriptions', 'Entertainment', 'Travel']],
            ['name' => 'Kids', 'kind' => CategoryKind::Out, 'categories' => ['School', 'Lessons', 'Childcare']],
            ['name' => 'Giving', 'kind' => CategoryKind::Out, 'categories' => ['Gifts', 'Donations']],
        ];
    }
}

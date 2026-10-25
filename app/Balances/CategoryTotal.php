<?php

namespace App\Balances;

use App\Models\Category;
use App\Money\Money;

/**
 * One line of a month's money in or out: a category (or none, for "Needs a
 * category") and its amount, shown as a plus amount on its side.
 */
final class CategoryTotal
{
    public function __construct(
        public readonly ?Category $category,
        public readonly Money $amount,
    ) {}

    /** "Food › Groceries", or "Needs a category". */
    public function label(): string
    {
        return $this->category?->label() ?? 'Needs a category';
    }
}

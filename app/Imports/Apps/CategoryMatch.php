<?php

namespace App\Imports\Apps;

use App\Models\Category;
use Illuminate\Support\Collection;

/**
 * Which of Keep's categories another app's category is suggested as (Keep
 * 0.3, mockup question WM19): only by the same name, never by similar
 * words. "Everyday Expenses: Groceries", "Groceries" and Keep's own
 * "Food › Groceries" all suggest Food › Groceries:
 *
 * - the whole name equals a Keep category's "Group › Name", ignoring case;
 * - or its last part (after the last ":" or "›") equals exactly one Keep
 *   category's name, ignoring case.
 *
 * Anything else is chosen by the person, starting at "Choose a category".
 */
final class CategoryMatch
{
    /**
     * @param  Collection<int, Category>  $categories  the categories that can be chosen (not retired), with their groups
     */
    public static function suggest(string $source, Collection $categories): ?Category
    {
        $whole = self::key($source);

        foreach ($categories as $category) {
            if (self::key($category->label()) === $whole) {
                return $category;
            }
        }

        $parts = preg_split('/\s*(?::|\x{203A})\s*/u', $source) ?: [$source];
        $last = self::key((string) end($parts));
        $hits = $categories->filter(fn (Category $c): bool => self::key($c->name) === $last)->values();

        return $hits->count() === 1 ? $hits->first() : null;
    }

    private static function key(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}

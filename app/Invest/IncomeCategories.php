<?php

namespace App\Invest;

use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\Models\Category;
use App\Models\CategoryGroup;
use Illuminate\Support\Facades\DB;

/**
 * The two money-in categories an investment's cash goes into (Keep 0.5,
 * decision Y16): Income › Dividends, a starter category since 0.5, and
 * Income › Interest, a starter category since 0.1. A dividend (and the money
 * in of a reinvested dividend) is counted in Dividends, interest in Interest.
 *
 * As with Bills › Interest and fees (App\Plan\Debt\InterestAndFees), an
 * install made before the category gets it the first time it is needed:
 * found by its name, ignoring case, among the money-in categories, in a group
 * called Income first (a retired one counts, so it is brought back rather
 * than made twice); when there is none, it is added to Income, and Income is
 * added if that group is gone too.
 */
final class IncomeCategories
{
    public const GROUP = 'Income';

    public const DIVIDENDS = 'Dividends';

    public const INTEREST = 'Interest';

    public function __construct(private readonly CategoryService $categories) {}

    public function find(string $name): ?Category
    {
        return Category::query()->with('group')
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->get()
            ->filter(fn (Category $c): bool => $c->kind === CategoryKind::In)
            ->sortBy(fn (Category $c): array => [mb_strtolower($c->group->name) === mb_strtolower(self::GROUP) ? 0 : 1, $c->id])
            ->first();
    }

    /** Income › Dividends, added (or brought back from retired) when it isn't there. */
    public function dividends(): Category
    {
        return $this->ensure(self::DIVIDENDS);
    }

    /** Income › Interest, added (or brought back from retired) when it isn't there. */
    public function interest(): Category
    {
        return $this->ensure(self::INTEREST);
    }

    private function ensure(string $name): Category
    {
        return DB::transaction(function () use ($name): Category {
            $category = $this->find($name);

            if ($category !== null) {
                return $category->isRetired() ? $this->categories->restore($category) : $category;
            }

            $group = CategoryGroup::query()->whereRaw('lower(name) = ?', [mb_strtolower(self::GROUP)])->first()
                ?? $this->categories->addGroup(self::GROUP, CategoryKind::In);

            return $this->categories->add($group, $name, CategoryKind::In);
        });
    }
}

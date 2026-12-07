<?php

namespace App\Plan\Debt;

use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\Models\Category;
use App\Models\CategoryGroup;
use Illuminate\Support\Facades\DB;

/**
 * The "Interest and fees" category (Keep 0.4, plan decision X13): a starter
 * category in Bills since 0.4 (App\Categories\StarterCategories), offered to
 * an install made before it, where the statement-balance helper needs it.
 *
 * It is found by its name, ignoring case: in a group called Bills first,
 * then in any money-out group (a retired one counts, so it is brought back
 * rather than made twice). When there is none, ensure() adds it to Bills,
 * and adds Bills if that group is gone too.
 */
final class InterestAndFees
{
    public const NAME = 'Interest and fees';

    public const GROUP = 'Bills';

    public function __construct(private readonly CategoryService $categories) {}

    public function find(): ?Category
    {
        $found = Category::query()->with('group')
            ->whereRaw('lower(name) = ?', [mb_strtolower(self::NAME)])
            ->get()
            ->sortBy(fn (Category $c): array => [mb_strtolower($c->group->name) === mb_strtolower(self::GROUP) ? 0 : 1, $c->kind === CategoryKind::Out ? 0 : 1, $c->id])
            ->first();

        return $found;
    }

    /** The category, added (or brought back from retired) when it isn't there. */
    public function ensure(): Category
    {
        return DB::transaction(function (): Category {
            $category = $this->find();

            if ($category !== null) {
                return $category->isRetired() ? $this->categories->restore($category) : $category;
            }

            $group = CategoryGroup::query()->whereRaw('lower(name) = ?', [mb_strtolower(self::GROUP)])->first()
                ?? $this->categories->addGroup(self::GROUP, CategoryKind::Out);

            return $this->categories->add($group, self::NAME, CategoryKind::Out);
        });
    }
}

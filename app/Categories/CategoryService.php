<?php

namespace App\Categories;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\BudgetAmount;
use App\Models\BudgetMove;
use App\Models\BudgetRollover;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\TransactionSplit;
use App\Support\KeepException;
use App\Support\Saving;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Categories and their groups (plan decision K5, mockup question KM18).
 *
 * The rules:
 * - One level of groups. Each category has its own kind, money in or money
 *   out, which starts as its group's.
 * - Rename changes the name everywhere, on old transactions too.
 * - Retire a category you no longer use: it stays on its transactions and in
 *   past totals, and can't be chosen for new ones. It can be brought back.
 * - Delete only a category that no transaction uses.
 * - Transfers take no category.
 */
final class CategoryService
{
    /**
     * Add the starter set to an install that has no categories yet. Returns
     * how many categories were added (none when some already exist).
     *
     * Two first pages at once (two tabs, two people, the browser test's four
     * workers just after setup) both find no group in the quick look below. So
     * the change takes the database's write lock before it looks again, and the
     * second one waits for the first and then adds nothing. Without that, on
     * SQLite the second failed at once with "database is locked" (a transaction
     * that has read cannot wait for a writer) and the page was a 500.
     */
    public function installStarterSet(): int
    {
        if (CategoryGroup::query()->exists()) {
            return 0;
        }

        return DB::transaction(function (): int {
            $this->takeWriteLock();

            if (CategoryGroup::query()->lockForUpdate()->exists()) {
                return 0;
            }

            $count = 0;

            foreach (StarterCategories::groups() as $position => $definition) {
                $group = $this->addGroup($definition['name'], $definition['kind'], $position + 1);

                foreach ($definition['categories'] as $name) {
                    $this->add($group, $name);
                    $count++;
                }
            }

            return $count;
        }, 3);
    }

    /**
     * SQLite: a write that changes nothing, as the change's first statement, so it
     * holds the write lock before it reads. A transaction that starts by writing
     * waits for another writer (the busy timeout, Anvil\Platform\Support\SqliteSafety);
     * one that read first and then writes cannot, and fails at once. The other
     * databases lock with lockForUpdate(), and a deadlock there is tried again
     * (DB::transaction's attempts).
     */
    private function takeWriteLock(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::update('update category_groups set position = position where 0 = 1');
        }
    }

    public function addGroup(string $name, CategoryKind $kind, ?int $position = null): CategoryGroup
    {
        $name = $this->name($name);
        $this->refuseTakenGroupName($name);

        return DB::transaction(function () use ($name, $kind, $position): CategoryGroup {
            $group = CategoryGroup::query()->create([
                'name' => $name,
                'kind' => $kind,
                'position' => $position ?? ((int) CategoryGroup::query()->max('position') + 1),
            ]);
            History::record(Action::GROUP_ADDED, 'category_group', $group->id, null, ['name' => $name, 'kind' => $kind->value]);

            return $group;
        });
    }

    public function renameGroup(CategoryGroup $group, string $name): CategoryGroup
    {
        $name = $this->name($name);
        $this->refuseTakenGroupName($name, $group);

        return DB::transaction(function () use ($group, $name): CategoryGroup {
            $before = ['name' => $group->name];
            $group->name = $name;
            $group->save();
            History::record(Action::GROUP_EDITED, 'category_group', $group->id, $before, ['name' => $name]);

            return $group;
        });
    }

    /** Delete a group that has no categories left in it. */
    public function deleteGroup(CategoryGroup $group): void
    {
        if ($group->categories()->exists()) {
            throw new KeepException("{$group->name} still has categories in it. Move or delete them first.");
        }

        DB::transaction(function () use ($group): void {
            $id = $group->id;
            $before = ['name' => $group->name, 'kind' => $group->kind->value];
            $group->delete();
            History::record(Action::GROUP_DELETED, 'category_group', $id, $before, null);
        });
    }

    /** Add a category to a group. Its kind starts as the group's. */
    public function add(CategoryGroup $group, string $name, ?CategoryKind $kind = null): Category
    {
        $name = $this->name($name);
        $this->refuseTakenName($group, $name);
        $kind ??= $group->kind;

        return DB::transaction(function () use ($group, $name, $kind): Category {
            $category = Category::query()->create([
                'category_group_id' => $group->id,
                'name' => $name,
                'kind' => $kind,
                'position' => (int) Category::query()->where('category_group_id', $group->id)->max('position') + 1,
            ]);
            History::record(Action::CATEGORY_ADDED, 'category', $category->id, null, [
                'group' => $group->name,
                'name' => $name,
                'kind' => $kind->value,
            ]);

            return $category;
        });
    }

    public function rename(Category $category, string $name): Category
    {
        $name = $this->name($name);

        return $this->change($category, ['name' => $name], fn () => $this->refuseTakenName($category->group, $name, $category));
    }

    /** Change whether a category counts as money in or money out. */
    public function setKind(Category $category, CategoryKind $kind): Category
    {
        return $this->change($category, ['kind' => $kind]);
    }

    /** Move a category to another group. It keeps its own kind. */
    public function move(Category $category, CategoryGroup $group): Category
    {
        return $this->change($category, ['category_group_id' => $group->id], fn () => $this->refuseTakenName($group, $category->name, $category));
    }

    public function retire(Category $category): Category
    {
        return Saving::run(function () use ($category): Category {
            $category->refresh();

            if ($category->isRetired()) {
                return $category;
            }

            $category->retired_at = Clock::utc();
            $category->save();
            History::record(Action::CATEGORY_RETIRED, 'category', $category->id, null, [
                'retired_at' => $category->retired_at->toIso8601String(),
                'used_on' => $this->usage($category),
            ]);

            return $category;
        });
    }

    /** Bring a retired category back, so it can be chosen again. */
    public function restore(Category $category): Category
    {
        return Saving::run(function () use ($category): Category {
            $category->refresh();

            if (! $category->isRetired()) {
                return $category;
            }

            $before = ['retired_at' => $category->retired_at->toIso8601String()];
            $category->retired_at = null;
            $category->save();
            History::record(Action::CATEGORY_RESTORED, 'category', $category->id, $before, null);

            return $category;
        });
    }

    /**
     * Delete a category nothing uses: no transaction, no split line and no
     * budget history. A used one is retired instead, so what it was used for
     * stays (Keep 0.3, fix A.2: deleting it removed its budget amounts,
     * rollover and moves with it).
     */
    public function delete(Category $category): void
    {
        Saving::run(function () use ($category): void {
            $this->deleteNow($category->refresh());
        });
    }

    /** delete(), once it is this save's turn: what uses the category is read as the last save left it. */
    private function deleteNow(Category $category): void
    {
        $used = $this->usage($category);

        if ($used === 0 && $this->hasBudgetHistory($category)) {
            throw new KeepException(sprintf(
                "%s has a budget history (amounts, a rollover or money moved), so it can't be deleted. Retire it instead: its budget history stays, and you can't choose it for new transactions.",
                $category->name,
            ));
        }

        if ($used > 0) {
            throw new KeepException(sprintf(
                "%s is used on %d %s, so it can't be deleted. Retire it instead: it stays on them, and you can't choose it for new ones.",
                $category->name,
                $used,
                $used === 1 ? 'transaction' : 'transactions',
            ));
        }

        DB::transaction(function () use ($category): void {
            $id = $category->id;
            $before = ['group' => $category->group->name, 'name' => $category->name, 'kind' => $category->kind->value];
            $category->delete();
            History::record(Action::CATEGORY_DELETED, 'category', $id, $before, null);
        });
    }

    /** Whether a category has any budget history: an amount, a rollover, or money moved to or from it. */
    public function hasBudgetHistory(Category $category): bool
    {
        return BudgetAmount::query()->where('category_id', $category->id)->exists()
            || BudgetRollover::query()->where('category_id', $category->id)->exists()
            || BudgetMove::query()->where('from_category_id', $category->id)->orWhere('to_category_id', $category->id)->exists();
    }

    /**
     * The categories with any budget history, by id, for the Categories page.
     *
     * @return array<int, true>
     */
    public static function withBudgetHistory(): array
    {
        $ids = [
            ...BudgetAmount::query()->distinct()->pluck('category_id')->all(),
            ...BudgetRollover::query()->pluck('category_id')->all(),
            ...BudgetMove::query()->whereNotNull('from_category_id')->distinct()->pluck('from_category_id')->all(),
            ...BudgetMove::query()->distinct()->pluck('to_category_id')->all(),
        ];

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /** How many transactions use a category, as theirs or on a split line. */
    public function usage(Category $category): int
    {
        return $category->transactions()->count()
            + TransactionSplit::query()->where('category_id', $category->id)->distinct()->count('transaction_id');
    }

    /**
     * The categories that can be chosen for a transaction: not retired, in
     * group order.
     *
     * @return Collection<int, Category>
     */
    public function choosable(): Collection
    {
        return Category::query()
            ->with('group')
            ->whereNull('retired_at')
            ->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->orderBy('category_groups.position')
            ->orderBy('categories.position')
            ->orderBy('categories.id')
            ->select('categories.*')
            ->get();
    }

    /**
     * The category to set on a transaction, checked: it exists and is not
     * retired. Null means no category.
     */
    public function forNewUse(?int $categoryId): ?Category
    {
        if ($categoryId === null) {
            return null;
        }

        $category = Category::query()->with('group')->find($categoryId);

        if ($category === null) {
            throw new KeepException('That category no longer exists. Choose another.');
        }

        if ($category->isRetired()) {
            throw new KeepException("{$category->name} is retired, so it can't be chosen. Bring it back on the Categories page first.");
        }

        return $category;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  (Closure(): mixed)|null  $check  what may refuse the change, asked once it is this save's turn
     */
    private function change(Category $category, array $values, ?Closure $check = null): Category
    {
        return Saving::run(function () use ($category, $values, $check): Category {
            $category->refresh();
            $check === null || $check();
            $before = [];
            $after = [];

            foreach ($values as $field => $value) {
                $old = $category->getAttribute($field);
                $category->setAttribute($field, $value);
                $new = $category->getAttribute($field);

                if ($old != $new) {
                    $before[$field] = $old instanceof CategoryKind ? $old->value : $old;
                    $after[$field] = $new instanceof CategoryKind ? $new->value : $new;
                }
            }

            if ($after !== []) {
                $category->save();
                History::record(Action::CATEGORY_EDITED, 'category', $category->id, $before, $after);
            }

            return $category;
        });
    }

    private function name(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '') {
            throw new KeepException('Give it a name.');
        }

        if (mb_strlen($name) > 100) {
            throw new KeepException('Keep the name to 100 characters.');
        }

        return $name;
    }

    private function refuseTakenName(CategoryGroup $group, string $name, ?Category $except = null): void
    {
        $taken = Category::query()
            ->where('category_group_id', $group->id)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->pluck('name')
            ->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name));

        if ($taken) {
            throw new KeepException("{$group->name} already has a category called {$name}.");
        }
    }

    private function refuseTakenGroupName(string $name, ?CategoryGroup $except = null): void
    {
        $taken = CategoryGroup::query()
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->pluck('name')
            ->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name));

        if ($taken) {
            throw new KeepException("There is already a group called {$name}.");
        }
    }
}

<?php

namespace Tests\Feature\Fixes;

use App\Budget\BudgetService;
use App\Categories\CategoryService;
use App\Models\BudgetAmount;
use App\Models\BudgetMove;
use App\Models\BudgetRollover;
use App\Models\Category;
use App\Money\Money;
use App\Support\KeepException;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, fix A.2: a category with any budget history (an amount, a
 * rollover, a move) counts as used, so it is retired, never deleted, and its
 * budget history stays.
 */
class CategoryBudgetHistoryTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    public function test_a_category_with_a_budget_amount_is_not_deleted(): void
    {
        $travel = $this->starter('Fun › Travel');
        app(BudgetService::class)->setAmounts('2026-03', [$travel->id => Money::of('200')]);

        $this->assertRefused($travel);
        $this->assertSame(1, BudgetAmount::query()->where('category_id', $travel->id)->count());
    }

    public function test_a_category_with_a_rollover_is_not_deleted(): void
    {
        $travel = $this->starter('Fun › Travel');
        app(BudgetService::class)->setRollover($travel, true);

        $this->assertRefused($travel);
        $this->assertSame(1, BudgetRollover::query()->where('category_id', $travel->id)->count());
    }

    public function test_a_category_with_a_budget_move_is_not_deleted(): void
    {
        $travel = $this->starter('Fun › Travel');
        $gifts = $this->starter('Giving › Gifts');
        app(BudgetService::class)->move('2026-03-10', $gifts, $travel, Money::of('25'));

        $this->assertRefused($travel);
        $this->assertSame(1, BudgetMove::query()->count());
    }

    public function test_the_categories_page_offers_retire_not_delete_for_a_budgeted_category(): void
    {
        $travel = $this->starter('Fun › Travel');
        app(BudgetService::class)->setAmounts('2026-03', [$travel->id => Money::of('200')]);

        $this->delete(route('categories.destroy', $travel))->assertSessionHasErrors('form');
        $this->assertNotNull(Category::query()->find($travel->id));
    }

    public function test_a_category_with_no_history_at_all_is_still_deleted(): void
    {
        $travel = $this->starter('Fun › Travel');
        app(CategoryService::class)->delete($travel);

        $this->assertNull(Category::query()->find($travel->id));
    }

    private function assertRefused(Category $category): void
    {
        try {
            app(CategoryService::class)->delete($category);
            $this->fail('A category with budget history was deleted.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('Retire it instead', $e->getMessage());
        }

        $this->assertNotNull(Category::query()->find($category->id));
    }
}

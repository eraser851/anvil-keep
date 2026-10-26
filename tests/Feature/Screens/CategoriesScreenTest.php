<?php

namespace Tests\Feature\Screens;

use App\Categories\CategoryKind;
use App\Models\Category;
use App\Models\CategoryGroup;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * Categories (plan item 6, K5; mockup screen 20): the starter set in groups,
 * each money in or money out (KM18), how often each is used, and add, rename,
 * retire, delete a never-used one, and bring a retired one back.
 */
class CategoriesScreenTest extends TestCase
{
    use BuildsTheHousehold;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTheHousehold();
    }

    public function test_the_groups_with_their_kind_and_how_often_each_is_used(): void
    {
        $paycheck = $this->category('Income › Paycheck');
        $used = $paycheck->transactions()->count();

        $this->get(route('categories.index'))->assertOk()->assertSeeInOrder([
            'Your categories',
            'Income', 'Money in', 'Paycheck', $used === 1 ? '1 transaction' : $used.' transactions', 'Rename', 'Retire',
            'Home', 'Money out', 'Rent or mortgage',
            'Kids', 'Childcare', 'Not used yet', 'Rename', 'Delete',
            'Retired categories (1)', 'Video rentals', 'Fun', 'August 2, 2026', 'Bring it back',
            'Add a category', 'A new group',
        ])->assertSee('Childcare has never been used, so it can be deleted.');
    }

    public function test_adding_to_a_group_and_to_a_new_group(): void
    {
        $home = CategoryGroup::query()->where('name', 'Home')->sole();

        $this->post(route('categories.store'), ['name' => 'Pet care', 'group' => (string) $home->id, 'kind' => 'out'])
            ->assertRedirect(route('categories.index'))->assertSessionHas('status', 'Added Home › Pet care.');
        $this->assertSame(CategoryKind::Out, Category::query()->where('name', 'Pet care')->sole()->kind);

        $this->post(route('categories.store'), ['name' => 'Garden', 'group' => 'new', 'new_group' => '', 'kind' => 'out'])
            ->assertSessionHasErrors(['new_group' => 'Give the new group a name.']);

        $this->post(route('categories.store'), ['name' => 'Rental income', 'group' => 'new', 'new_group' => 'Side work', 'kind' => 'in'])
            ->assertSessionHas('status', 'Added Side work › Rental income.');
        $this->assertSame(CategoryKind::In, CategoryGroup::query()->where('name', 'Side work')->sole()->kind);

        $this->post(route('categories.store'), ['name' => 'pet care', 'group' => (string) $home->id, 'kind' => 'out'])
            ->assertSessionHasErrors(['form' => 'Home already has a category called pet care.']);
    }

    public function test_renaming_changes_the_name_everywhere(): void
    {
        $groceries = $this->category('Food › Groceries');

        $this->put(route('categories.update', $groceries), ['name' => 'Groceries and household'])->assertSessionHas('status', 'Renamed Groceries to Groceries and household.');

        $this->get(route('spending'))->assertSee('Food › Groceries and household');
    }

    public function test_retiring_a_used_category_and_bringing_it_back(): void
    {
        $travel = $this->category('Fun › Travel');

        $this->post(route('categories.retire', $travel))->assertSessionHas('status', 'Retired Fun › Travel.');
        $this->assertTrue($travel->refresh()->isRetired());

        // It stays on its transactions and in October's totals, and can't be chosen for new ones.
        $this->get(route('spending'))->assertSee('Fun › Travel')->assertSee('$730.60');
        $this->get(route('transactions.create'))->assertDontSee('>Travel</option>', false);

        $this->post(route('categories.restore', $travel))->assertSessionHas('status', 'Brought back Fun › Travel.');
        $this->assertFalse($travel->refresh()->isRetired());
    }

    public function test_only_a_category_never_used_can_be_deleted(): void
    {
        $childcare = $this->category('Kids › Childcare');
        $groceries = $this->category('Food › Groceries');

        $this->delete(route('categories.destroy', $groceries))->assertSessionHasErrors('form');
        $this->assertTrue(Category::query()->whereKey($groceries->id)->exists());

        $this->delete(route('categories.destroy', $childcare))->assertSessionHas('status', 'Deleted Kids › Childcare.');
        $this->assertFalse(Category::query()->whereKey($childcare->id)->exists());
    }
}

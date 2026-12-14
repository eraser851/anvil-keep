<?php

namespace Tests\Feature\Categories;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\History\Action;
use App\History\History;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Money\Money;
use App\Support\KeepException;
use App\Transactions\TransactionService;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

class CategoryServiceTest extends TestCase
{
    use RunsOnEngines;

    private function categories(): CategoryService
    {
        return app(CategoryService::class);
    }

    private function find(string $group, string $name): Category
    {
        return Category::query()->with('group')->whereHas('group', fn ($q) => $q->where('name', $group))->where('name', $name)->firstOrFail();
    }

    public function test_the_starter_set_is_one_level_of_groups_each_with_its_kind(): void
    {
        $this->assertSame(31, $this->categories()->installStarterSet());
        $this->assertSame(0, $this->categories()->installStarterSet(), 'The starter set is added only once.');

        $groups = CategoryGroup::query()->orderBy('position')->get();
        $this->assertSame(['Income', 'Home', 'Bills', 'Food', 'Transportation', 'Shopping', 'Health', 'Fun', 'Kids', 'Giving'], $groups->pluck('name')->all());
        $this->assertSame(CategoryKind::In, $groups[0]->kind);
        $this->assertTrue($groups->slice(1)->every(fn (CategoryGroup $g): bool => $g->kind === CategoryKind::Out));

        $this->assertSame('Food › Groceries', $this->find('Food', 'Groceries')->label());
        $this->assertSame(CategoryKind::In, $this->find('Income', 'Paycheck')->kind);
        $this->assertSame(CategoryKind::Out, $this->find('Home', 'Rent or mortgage')->kind);
        $this->assertSame(['Paycheck', 'Interest', 'Dividends', 'Gifts received', 'Other income'], $groups[0]->categories->pluck('name')->all());
    }

    public function test_each_category_has_its_own_kind_starting_as_its_groups(): void
    {
        $this->categories()->installStarterSet();
        $shopping = CategoryGroup::query()->where('name', 'Shopping')->firstOrFail();

        $resale = $this->categories()->add($shopping, 'Resale income', CategoryKind::In);
        $gear = $this->categories()->add($shopping, 'Gear');

        $this->assertSame(CategoryKind::In, $resale->kind);
        $this->assertSame(CategoryKind::Out, $gear->kind);

        $this->categories()->setKind($gear, CategoryKind::In);
        $this->assertSame(['kind' => 'out'], History::of('category', $gear->id)->first()->old_values);
    }

    public function test_names_are_unique_within_a_group(): void
    {
        $this->categories()->installStarterSet();

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage('Food already has a category called groceries.');

        $this->categories()->add(CategoryGroup::query()->where('name', 'Food')->firstOrFail(), 'groceries');
    }

    public function test_rename_changes_the_name_everywhere(): void
    {
        $this->categories()->installStarterSet();
        $account = app(AccountService::class)->add('Checking', AccountKind::Checking, Money::zero(), '2026-09-30');
        $groceries = $this->find('Food', 'Groceries');
        $transaction = app(TransactionService::class)->add($account, '2026-10-02', Money::of('-86.43'), 'Market', $groceries->id);

        $this->categories()->rename($groceries, 'Groceries and household');

        $this->assertSame('Food › Groceries and household', $transaction->refresh()->category->label());
        $this->assertSame(['name' => 'Groceries'], History::of('category', $groceries->id)->first()->old_values);
    }

    public function test_a_retired_category_stays_on_its_transactions_and_in_totals_but_cannot_be_chosen(): void
    {
        $this->categories()->installStarterSet();
        $account = app(AccountService::class)->add('Checking', AccountKind::Checking, Money::zero(), '2026-09-30');
        $furniture = $this->find('Home', 'Furniture');
        $table = app(TransactionService::class)->add($account, '2026-10-02', Money::of('-300'), 'Table', $furniture->id);

        $this->categories()->retire($furniture);

        $this->assertSame($furniture->id, $table->refresh()->category_id);
        $this->assertSame('$300.00', collect(app(Balances::class)->spendingMonth(2026, 10)->out)->first()->amount->format());
        $this->assertFalse($this->categories()->choosable()->contains('id', $furniture->id));

        try {
            app(TransactionService::class)->add($account, '2026-10-03', Money::of('-50'), 'Lamp', $furniture->id);
            $this->fail('A retired category was chosen for a new transaction.');
        } catch (KeepException $e) {
            $this->assertStringContainsString('Furniture is retired', $e->getMessage());
        }

        // Editing another field of a transaction that has it keeps it.
        app(TransactionService::class)->edit($table, ['memo' => 'Oak']);
        $this->assertSame($furniture->id, $table->refresh()->category_id);

        $this->categories()->restore($furniture);
        $this->assertTrue($this->categories()->choosable()->contains('id', $furniture->id));
        $this->assertSame([Action::CATEGORY_RESTORED, Action::CATEGORY_RETIRED], History::of('category', $furniture->id)->take(2)->pluck('action')->all());
    }

    public function test_only_a_category_no_transaction_uses_can_be_deleted(): void
    {
        $this->categories()->installStarterSet();
        $account = app(AccountService::class)->add('Checking', AccountKind::Checking, Money::zero(), '2026-09-30');
        $childcare = $this->find('Kids', 'Childcare');
        $school = $this->find('Kids', 'School');
        app(TransactionService::class)->add($account, '2026-10-18', Money::of('-40'), 'Lunch account', $school->id);

        $this->categories()->delete($childcare);
        $this->assertNull($childcare->fresh());

        $this->expectException(KeepException::class);
        $this->expectExceptionMessage("School is used on 1 transaction, so it can't be deleted. Retire it instead");

        $this->categories()->delete($school);
    }

    public function test_a_group_is_deleted_only_when_empty(): void
    {
        $this->categories()->installStarterSet();
        $pets = $this->categories()->addGroup('Pets', CategoryKind::Out);
        $food = CategoryGroup::query()->where('name', 'Food')->firstOrFail();

        $this->categories()->deleteGroup($pets);
        $this->assertNull($pets->fresh());

        $this->expectException(KeepException::class);
        $this->categories()->deleteGroup($food);
    }
}

<?php

namespace App\Http\Controllers;

use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\TaxTag;
use App\Models\Transaction;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Categories (plan item 6, plan decision K5): the starter set in one level of
 * groups, each money in or money out, with how often each is used. Add,
 * rename and retire; delete only a category never used; bring a retired one
 * back. Each category has its own kind, which starts as its group's (mockup
 * question KM18).
 */
class CategoryController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly CategoryService $categories) {}

    public function index(): View
    {
        $groups = CategoryGroup::query()->with('categories.suggestedTag')->orderBy('position')->orderBy('id')->get();
        $usage = Transaction::query()->whereNotNull('category_id')->groupBy('category_id')
            ->select('category_id', DB::raw('count(*) as total'))->pluck('total', 'category_id')
            ->map(static fn (mixed $count): int => (int) $count)->all();

        return view('categories.index', [
            'groups' => $groups,
            'retired' => Category::query()->with('group')->whereNotNull('retired_at')->orderBy('retired_at')->orderBy('id')->get(),
            'usage' => $usage,
            'budgeted' => CategoryService::withBudgetHistory(),
            // Keep 0.6: a category can suggest a tax tag once there are tags.
            'hasTaxTags' => TaxTag::query()->exists(),
            'values' => [
                'name' => old('name', ''),
                'group' => old('group', (string) ($groups->firstWhere('kind', CategoryKind::Out)?->id ?? $groups->first()?->id ?? 'new')),
                'new_group' => old('new_group', ''),
                'kind' => old('kind', CategoryKind::Out->value),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'group' => ['required', 'string'],
            'new_group' => ['nullable', 'string', 'max:100', 'required_if:group,new'],
            'kind' => ['required', Rule::enum(CategoryKind::class)],
        ], [
            'name.required' => 'Give the category a name.',
            'name.max' => 'Keep the name to 100 characters.',
            'new_group.required_if' => 'Give the new group a name.',
            'new_group.max' => 'Keep the group\'s name to 100 characters.',
        ]);

        return $this->orBack(function () use ($data): RedirectResponse {
            $kind = CategoryKind::from($data['kind']);
            $group = $data['group'] === 'new'
                ? $this->categories->addGroup((string) $data['new_group'], $kind)
                : CategoryGroup::query()->findOrFail((int) $data['group']);
            $category = $this->categories->add($group, $data['name'], $kind);

            return redirect()->route('categories.index')->with('status', 'Added '.$category->label().'.');
        });
    }

    /** Rename: the name changes everywhere, on old transactions too. */
    public function update(Request $request, Category $category): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']], [
            'name.required' => 'Give it a name.',
            'name.max' => 'Keep the name to 100 characters.',
        ]);

        return $this->orBack(function () use ($category, $data): RedirectResponse {
            $old = $category->name;
            $this->categories->rename($category, $data['name']);

            return redirect()->route('categories.index')->with('status', $old === $category->name ? 'The name is the same.' : "Renamed {$old} to {$category->name}.");
        });
    }

    public function retire(Category $category): RedirectResponse
    {
        $this->categories->retire($category);

        return redirect()->route('categories.index')->with('status', "Retired {$category->label()}.")
            ->with('status_detail', 'It stays on its transactions, and you can bring it back from the retired categories below.');
    }

    public function restore(Category $category): RedirectResponse
    {
        $this->categories->restore($category);

        return redirect()->route('categories.index')->with('status', "Brought back {$category->label()}.");
    }

    public function destroy(Category $category): RedirectResponse
    {
        return $this->orBack(function () use ($category): RedirectResponse {
            $label = $category->label();
            $this->categories->delete($category);

            return redirect()->route('categories.index')->with('status', "Deleted {$label}.");
        });
    }
}

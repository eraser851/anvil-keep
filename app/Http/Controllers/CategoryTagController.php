<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Category;
use App\Models\TaxTag;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Money\Money;
use App\Support\Show;
use App\Taxes\TagService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A category's suggested tax tag (Keep 0.6, plan section A, Z4; mockup
 * category-tag): new transactions in the category are tagged when they are
 * saved or imported, marked "by category"; past ones only through the
 * preview here, from a day the person chooses (or all of them), leaving out
 * any the person took the tag off.
 */
class CategoryTagController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly TagService $tags) {}

    public function show(Request $request, Category $category): View
    {
        $category->load(['group', 'suggestedTag']);
        $from = self::day($request->query('from'));
        $past = $this->tags->categoryPast($category, $from);

        return view('categories.tax-tag', [
            'category' => $category,
            'tags' => TaxTag::query()->where(fn ($q) => $q->whereNull('retired_at')->orWhere('id', $category->suggested_tax_tag_id))->orderBy('position')->get(),
            'from' => $from,
            'past' => $past,
            'pastTotal' => Money::ofMinor(array_sum($past->map(fn (Transaction|TransactionSplit $i): int => $i->amount_minor)->all())),
        ]);
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $data = $request->validate(['tag' => ['nullable', 'integer', Rule::exists('tax_tags', 'id')]], ['tag.exists' => 'That tag no longer exists. Choose another.']);

        return $this->orBack(function () use ($category, $data): RedirectResponse {
            $tag = isset($data['tag']) ? TaxTag::query()->findOrFail((int) $data['tag']) : null;
            $this->tags->suggest($category, $tag);

            return redirect()->route('categories.tag', $category)
                ->with('status', $tag === null ? "{$category->label()} suggests no tag." : "{$category->label()} suggests {$tag->name}.")
                ->with('status_detail', $tag === null ? 'Tags already on transactions stay.' : 'New transactions in it are tagged when they are saved or imported. Past ones only through the preview below.');
        });
    }

    public function apply(Request $request, Category $category): RedirectResponse
    {
        $category->load('suggestedTag');
        $from = self::day($request->input('from'));

        return $this->orBack(function () use ($category, $from): RedirectResponse {
            $done = $this->tags->applyCategoryPast($category, $from);

            return redirect()->route('categories.tag', array_filter([$category, 'from' => $from]))
                ->with('status', $done === 0 ? 'Nothing in the past needed it.' : 'Tagged '.Show::count($done, 'past transaction').' '.$category->suggestedTag?->name.', by category.');
        });
    }

    private static function day(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;
    }
}

<?php

namespace App\Http\Controllers;

use App\Categories\CategoryKind;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Plan\Gauge\Gauge;
use App\Support\DateOnly;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Plan › Goals › Emergency fund (Keep 0.4, plan section B, decision X4;
 * mockups XM11 to XM14): months of essentials covered, the two figures
 * behind it, the six months as a table, the target and the source; and
 * marking the essential categories, the suggested set offered on first use
 * with nothing marked until it is saved.
 */
class GaugeController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly Gauge $gauge) {}

    public function show(): View
    {
        $today = DateOnly::today()->format('Y-m-d');

        return view('plan.gauge', [
            'today' => $today,
            'gauge' => $this->gauge->figures($today),
            'categories' => $this->gauge->essentialCategories(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'source' => ['required', ValidationRule::in([Gauge::HISTORY, Gauge::BUDGET, Gauge::TYPED_SOURCE])],
            'target' => ['nullable', ValidationRule::in(['3', '6', 'other', 'none'])],
            'months' => ['nullable', 'integer', 'min:1', 'max:99'],
            'typed' => ['nullable', 'string', 'max:40'],
        ], [
            'source.required' => 'Choose where the monthly figure comes from.',
            'months.integer' => 'Enter a whole number of months, from 1 to 99.',
            'months.min' => 'Enter a whole number of months, from 1 to 99.',
            'months.max' => 'Enter a whole number of months, from 1 to 99.',
        ]);

        $typed = null;

        if (($data['typed'] ?? '') !== '') {
            try {
                $typed = AmountParser::parse((string) $data['typed'])->abs();
            } catch (AmountException $e) {
                return back()->withInput()->withErrors(['typed' => $e->getMessage()]);
            }
        }

        $target = $data['target'] ?? 'other';
        $months = match ($target) {
            '3' => 3,
            '6' => 6,
            'none' => null,
            default => isset($data['months']) ? (int) $data['months'] : null,
        };

        return $this->orBack(function () use ($data, $typed, $months): RedirectResponse {
            $this->gauge->saveSettings($data['source'], $typed, $months);

            return redirect()->route('gauge')->with('status', 'Saved the emergency fund\'s target and source.');
        });
    }

    public function essential(): View
    {
        $first = ! $this->gauge->essentialsSaved();
        $marked = $first ? $this->gauge->suggestedIds() : Category::query()->where('essential', true)->pluck('id')->all();

        return view('plan.essential', [
            'first' => $first,
            'marked' => array_flip(array_map('intval', old('essential', $marked))),
            'groups' => CategoryGroup::query()->with(['categories' => fn ($q) => $q->where('kind', CategoryKind::Out->value)->whereNull('retired_at')->orderBy('position')->orderBy('id')])
                ->orderBy('position')->orderBy('id')->get()->filter(fn (CategoryGroup $g): bool => $g->categories->isNotEmpty())->values(),
        ]);
    }

    public function saveEssential(Request $request): RedirectResponse
    {
        $data = $request->validate(['essential' => ['nullable', 'array'], 'essential.*' => ['integer']]);
        $count = $this->gauge->saveEssentials(array_map('intval', $data['essential'] ?? []));

        return redirect()->route('gauge')->with('status', $count === 1 ? 'Saved 1 category as essential.' : "Saved {$count} categories as essential.");
    }
}

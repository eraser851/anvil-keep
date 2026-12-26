<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Rule;
use App\Models\TaxTag;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Rules\RuleService;
use App\Support\DateOnly;
use App\Support\Show;
use App\Taxes\RuleTags;
use App\Taxes\TagService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Spending › Rules (Keep 0.2, plan decisions V6 and V7; mockup questions
 * VM12, VM13 and VM15): the rules in order, each with what it looks for,
 * what it sets and how many transactions it set; adding one (also from the
 * offer after a change by hand), editing, moving up and down, turning off,
 * deleting; and applying them to the past after a preview.
 */
class RuleController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly RuleService $rules,
        private readonly CategoryService $categories,
    ) {}

    public function index(): View
    {
        return view('rules.index', [
            'rules' => $this->rules->all(),
            'counts' => $this->rules->counts(DateOnly::today()->subMonthsNoOverflow(12)->format('Y-m-d')),
        ]);
    }

    public function create(Request $request): View
    {
        return view('rules.form', $this->form(null, $request));
    }

    public function store(Request $request): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($request, $values): RedirectResponse {
            $rule = $this->rules->add($values);
            $detail = 'The next import uses it.';

            if ($request->boolean('apply_past')) {
                $result = $this->rules->applyToPast($rule);
                $detail = $result['changed'] === 0
                    ? 'Nothing in the past needed it.'
                    : 'It changed '.Show::count($result['changed'], 'transaction').' from before: only what still needed a category or still showed the bank\'s name'.($result['tags'] > 0 ? ', and '.Show::count($result['tags'], 'tag').' added' : '').'.';
            }

            $back = (string) $request->input('back', '');

            return redirect()->to(str_starts_with($back, url('/').'/') ? $back : route('rules.index'))->with('status', "Made the rule {$rule->name}.")->with('status_detail', $detail);
        });
    }

    public function edit(Request $request, Rule $rule): View
    {
        return view('rules.form', $this->form($rule, $request) + ['past' => count($this->rules->pastChanges($rule)) + count(app(TagService::class)->rulePast($rule)), 'did' => RuleTags::did($rule)]);
    }

    public function update(Request $request, Rule $rule): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($request, $rule, $values): RedirectResponse {
            $this->rules->update($rule, $values);
            $detail = null;

            if ($request->boolean('apply_past')) {
                $result = $this->rules->applyToPast($rule);
                $detail = $result['changed'] === 0 ? 'Nothing in the past needed it.' : 'It changed '.Show::count($result['changed'], 'transaction').' from before.';
            }

            return redirect()->route('rules.index')->with('status', "Saved the rule {$rule->name}.")->with('status_detail', $detail);
        });
    }

    public function move(Request $request, Rule $rule): RedirectResponse
    {
        $this->rules->move($rule, $request->input('direction') === 'up' ? 'up' : 'down');

        // Moved from "Change the order": back to it, saying where the rule stands now.
        return redirect()->route('rules.index', $request->boolean('order') ? ['order' => 1] : [])
            ->with('status', "Moved {$rule->name} ".($request->input('direction') === 'up' ? 'up.' : 'down.'))
            ->with('status_detail', 'It is now number '.$rule->refresh()->position.' of '.Rule::query()->count().'.');
    }

    public function toggle(Rule $rule): RedirectResponse
    {
        $this->rules->setEnabled($rule, ! $rule->enabled);

        return redirect()->route('rules.index')->with('status', $rule->enabled ? "Turned {$rule->name} on." : "Turned {$rule->name} off: it keeps its place and sets nothing.");
    }

    public function destroy(Rule $rule): RedirectResponse
    {
        $name = $rule->name;
        $this->rules->delete($rule);

        return redirect()->route('rules.index')->with('status', "Deleted the rule {$name}.")->with('status_detail', 'What it set stays as it is.');
    }

    /** "Apply to past": what every rule that is on would change, before anything changes. */
    public function preview(): View
    {
        $changes = $this->rules->pastChanges();

        return view('rules.apply', [
            'changes' => $changes,
            // Keep 0.6: the tags the rules would add.
            'tagChanges' => app(TagService::class)->rulePast(),
            'names' => count(array_filter($changes, fn (array $c): bool => $c['payee'])),
            'categoriesSet' => count(array_filter($changes, fn (array $c): bool => $c['category'])),
        ]);
    }

    public function apply(): RedirectResponse
    {
        $result = $this->rules->applyToPast();

        return redirect()->route('rules.index')->with('status', $result['changed'] === 0 ? 'Nothing in the past needed the rules.' : 'The rules changed '.Show::count($result['changed'], 'transaction').'.')
            ->with('status_detail', $result['changed'] === 0 ? null : Show::count($result['names'], 'payee').' renamed, '.Show::count($result['categories'], 'category', 'categories').' set'.($result['tags'] > 0 ? ', '.Show::count($result['tags'], 'tax tag').' added' : '').'. Anything you set yourself stayed.');
    }

    /** @return array<string, mixed> */
    private function form(?Rule $rule, Request $request): array
    {
        $q = fn (string $key, mixed $default = null): mixed => old($key, $request->query($key, $default));

        return [
            'rule' => $rule,
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'categories' => $this->categories->choosable(),
            'tags' => TaxTag::query()->where(fn ($q) => $q->whereNull('retired_at')->orWhere('id', $rule?->tax_tag_id))->orderBy('position')->get(),
            'back' => (string) $request->query('back', ''),
            'values' => [
                'name' => $q('name', $rule?->name ?? ''),
                'match_field' => $q('match_field', $rule?->match_field ?? Rule::PAYEE),
                'match_op' => $q('match_op', $rule?->match_op ?? Rule::IS),
                'match_text' => $q('match_text', $rule?->match_text ?? ''),
                'account' => $q('account', $rule?->account_id),
                'direction' => $q('direction', $rule?->direction ?? ''),
                'amount_min' => $q('amount_min', $rule?->amount_min_minor === null ? '' : Money::ofMinor($rule->amount_min_minor)->toPlainString()),
                'amount_max' => $q('amount_max', $rule?->amount_max_minor === null ? '' : Money::ofMinor($rule->amount_max_minor)->toPlainString()),
                'set_payee' => $q('set_payee', $rule?->set_payee ?? ''),
                'set_category' => $q('set_category', $rule?->set_category_id),
                'set_transfer' => $q('set_transfer', $rule?->set_transfer_account_id),
                'set_tag' => $q('set_tag', $rule?->tax_tag_id),
                'enabled' => (bool) $q('enabled', $rule?->enabled ?? true),
            ],
        ];
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function validated(Request $request): array|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'match_field' => ['required', ValidationRule::in([Rule::BANK, Rule::PAYEE])],
            'match_op' => ['required', ValidationRule::in([Rule::IS, Rule::STARTS_WITH, Rule::CONTAINS])],
            'match_text' => ['required', 'string', 'max:255'],
            'account' => ['nullable', 'integer', ValidationRule::exists('accounts', 'id')],
            'direction' => ['nullable', ValidationRule::in(['', 'in', 'out'])],
            'amount_min' => ['nullable', 'string', 'max:40'],
            'amount_max' => ['nullable', 'string', 'max:40'],
            'set_payee' => ['nullable', 'string', 'max:255'],
            'set_category' => ['nullable', 'integer', ValidationRule::exists('categories', 'id')],
            'set_transfer' => ['nullable', 'integer', ValidationRule::exists('accounts', 'id')],
            'set_tag' => ['nullable', 'integer', ValidationRule::exists('tax_tags', 'id')],
            'enabled' => ['nullable', 'boolean'],
        ], [
            'match_text.required' => 'Enter the text the rule looks for.',
        ]);

        $amounts = [];

        foreach (['amount_min', 'amount_max'] as $field) {
            $text = trim((string) ($data[$field] ?? ''));

            try {
                $amounts[$field] = $text === '' ? null : AmountParser::parse($text)->abs();
            } catch (AmountException $e) {
                return back()->withInput()->withErrors([$field => $e->getMessage()]);
            }
        }

        return [
            'name' => $data['name'] ?? '',
            'match_field' => $data['match_field'],
            'match_op' => $data['match_op'],
            'match_text' => $data['match_text'],
            'account_id' => isset($data['account']) ? (int) $data['account'] : null,
            'direction' => ($data['direction'] ?? '') === '' ? null : $data['direction'],
            'amount_min' => $amounts['amount_min'],
            'amount_max' => $amounts['amount_max'],
            'set_payee' => $data['set_payee'] ?? null,
            'set_category_id' => isset($data['set_category']) ? (int) $data['set_category'] : null,
            'set_transfer_account_id' => isset($data['set_transfer']) ? (int) $data['set_transfer'] : null,
            'tax_tag_id' => isset($data['set_tag']) ? (int) $data['set_tag'] : null,
            'enabled' => $request->has('enabled') ? $request->boolean('enabled') : true,
        ];
    }
}

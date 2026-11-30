<?php

namespace App\Http\Controllers;

use App\Accounts\AccountKind;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Goal;
use App\Models\GoalEntry;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Plan\Gauge\Gauge;
use App\Plan\Goals\Goals;
use App\Plan\Goals\GoalService;
use App\Plan\PlanChart;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule as ValidationRule;

/**
 * Plan › Goals (Keep 0.4, plan section A and G; mockups XM3 to XM9): the
 * gauge's summary at the top, each goal with what it has saved, what it
 * needs a month and its pace, an account that holds less than its
 * earmarks; one goal with its chart, its table and its entries; adding and
 * changing a goal. Arithmetic only: nothing here says what to save.
 */
class GoalController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly Goals $goals,
        private readonly GoalService $service,
        private readonly Gauge $gauge,
    ) {}

    public function index(): View
    {
        $today = DateOnly::today()->format('Y-m-d');
        $gauge = $this->gauge->figures($today);
        $goals = $this->goals->current();
        $items = [];
        $accounts = [];

        foreach ($goals as $goal) {
            $items[] = ['goal' => $goal, 'figures' => $this->goals->figures($goal, $today, $gauge->monthly)];

            if ($goal->isEarmark() && $goal->account !== null) {
                $accounts[$goal->account->id] = $goal->account;
            }
        }

        $earmarks = [];

        foreach ($accounts as $account) {
            $earmarks[] = ['account' => $account] + $this->goals->earmarks($account, $today);
        }

        return view('plan.goals', [
            'today' => $today,
            'gauge' => $gauge,
            'items' => $items,
            'earmarks' => $earmarks,
            'archived' => Goal::query()->where('status', Goal::ARCHIVED)->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        return view('plan.goal-form', $this->form(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($values): RedirectResponse {
            $goal = $this->service->add($values);

            return redirect()->route('goals.show', $goal)->with('status', "Added {$goal->name}.");
        });
    }

    public function show(Goal $goal): View
    {
        $today = DateOnly::today()->format('Y-m-d');
        $gauge = $goal->is_emergency ? $this->gauge->figures($today) : null;
        $figures = $this->goals->figures($goal, $today, $gauge?->monthly);
        $earmarks = $goal->isEarmark() && $goal->account !== null ? $this->goals->earmarks($goal->account, $today) : null;

        $points = array_map(fn (array $s): array => [
            'label' => $s['today'] ? 'Today' : DateOnly::parse($s['date'])->format('M'),
            'value' => $s['saved'],
            'title' => Show::shortDay($s['date']).': '.$s['saved']->format(),
        ], $figures->series);
        $first = $figures->series[0];
        $finding = $goal->name.': '.$figures->saved->format().' saved on '.Show::shortDay($today)
            .(count($figures->series) > 1 ? ', from '.$first['saved']->format().' at the end of '.Month::label(Month::of($first['date'])) : '').'.';
        $chart = PlanChart::line($points, $figures->target, null, $finding, implode('; ', array_map(static fn (array $p): string => $p['title'], $points)).'.', [count($points) > 1 ? Show::shortDay($first['date']) : 'Today', count($points) > 1 ? 'Today' : '']);

        $transfers = collect();

        if ($goal->isEarmark() && $goal->account !== null) {
            $transfers = Transaction::query()->with('peer.account')->where('account_id', $goal->account_id)->whereNotNull('transfer_peer_id')
                ->where('date', '<=', $today)->orderByDesc('date')->orderByDesc('id')->limit(24)->get();
        }

        return view('plan.goal', [
            'goal' => $goal,
            'today' => $today,
            'figures' => $figures,
            'earmarks' => $earmarks,
            'chart' => $chart,
            'entries' => GoalEntry::query()->with('transaction.peer.account')->where('goal_id', $goal->id)->orderBy('date')->orderBy('id')->get(),
            'transfers' => $transfers,
        ]);
    }

    public function edit(Goal $goal): View
    {
        return view('plan.goal-form', $this->form($goal));
    }

    public function update(Request $request, Goal $goal): RedirectResponse
    {
        $values = $this->validated($request);

        if ($values instanceof RedirectResponse) {
            return $values;
        }

        return $this->orBack(function () use ($goal, $values): RedirectResponse {
            $this->service->update($goal, $values);

            return redirect()->route('goals.show', $goal)->with('status', "Saved {$goal->name}.");
        });
    }

    public function status(Request $request, Goal $goal): RedirectResponse
    {
        $status = (string) $request->input('status');

        return $this->orBack(function () use ($goal, $status): RedirectResponse {
            $this->service->setStatus($goal, $status);
            $message = match ($status) {
                Goal::REACHED => "Marked {$goal->name} as reached.",
                Goal::ARCHIVED => "Archived {$goal->name}.",
                default => "{$goal->name} is active again.",
            };

            return redirect()->route($status === Goal::ARCHIVED ? 'plan' : 'goals.show', $status === Goal::ARCHIVED ? [] : $goal)->with('status', $message);
        });
    }

    public function destroy(Goal $goal): RedirectResponse
    {
        $name = $goal->name;
        $this->service->delete($goal);

        return redirect()->route('plan')->with('status', "Deleted {$name}.")->with('status_detail', 'Its entries went with it; no transaction changed.');
    }

    public function storeEntry(Request $request, Goal $goal): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', 'max:40'],
            'direction' => ['required', ValidationRule::in(['in', 'out'])],
            'memo' => ['nullable', 'string', 'max:255'],
            'transfer' => ['nullable', 'integer'],
        ], [
            'date.required' => 'Choose the date.',
            'date.date_format' => 'Choose the date.',
            'amount.required' => 'Enter the amount.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount'])->abs();
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        $transfer = isset($data['transfer']) ? Transaction::query()->find($data['transfer']) : null;

        return $this->orBack(function () use ($goal, $data, $amount, $transfer): RedirectResponse {
            $entry = $this->service->addEntry($goal, $data['date'], $data['direction'] === 'out' ? $amount->negated() : $amount, $data['memo'] ?? null, $transfer);

            return redirect()->route('goals.show', $goal)->with('status', ($entry->amount_minor < 0 ? 'Took back ' : 'Set aside ').$entry->amount()->abs()->format().' on '.Show::shortDay($entry->date).'.');
        });
    }

    public function destroyEntry(Goal $goal, GoalEntry $entry): RedirectResponse
    {
        abort_unless($entry->goal_id === $goal->id, 404);
        $this->service->deleteEntry($entry);

        return redirect()->route('goals.show', $goal)->with('status', 'Removed the entry of '.$entry->amount()->formatSigned().' on '.Show::shortDay($entry->date).'.');
    }

    /** @return array<string, mixed> */
    private function form(?Goal $goal): array
    {
        $today = DateOnly::today()->format('Y-m-d');
        $accounts = Account::query()->orderBy('name')->get()->filter(fn (Account $a): bool => ! in_array($a->kind, [AccountKind::Credit, AccountKind::Loan], true) && (! $a->isArchived() || $a->id === $goal?->account_id))->values();
        $help = [];

        foreach ($accounts as $account) {
            $e = $this->goals->earmarks($account, $today);
            $help[$account->id] = $account->name.': '.$e['balance']->format().($e['earmarks']->isZero() ? '' : ', of which '.$e['free']->format().' is not earmarked').'.';
        }

        return [
            'goal' => $goal,
            'accounts' => $accounts,
            'accountHelp' => $help,
            'emergencyTaken' => Goal::query()->where('is_emergency', true)->where('status', '!=', Goal::ARCHIVED)->when($goal !== null, fn ($q) => $q->whereKeyNot($goal->id))->value('name'),
            'values' => [
                'name' => old('name', $goal?->name ?? ''),
                'target' => old('target', $goal?->target()?->toPlainString() ?? ''),
                'target_months' => old('target_months', $goal?->target_months === null ? '' : (string) $goal->target_months),
                'target_date' => old('target_date', $goal?->target_date?->format('Y-m-d') ?? ''),
                'money' => old('money', $goal?->money ?? Goal::EARMARK),
                'account' => old('account', $goal?->account_id),
                'starts_on' => old('starts_on', $goal?->starts_on->format('Y-m-d') ?? $today),
                'emergency' => (bool) old('emergency', $goal?->is_emergency ?? false),
            ],
        ];
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function validated(Request $request): array|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'target' => ['nullable', 'string', 'max:40'],
            'target_months' => ['nullable', 'integer', 'min:1', 'max:99'],
            'target_date' => ['nullable', 'date_format:Y-m-d'],
            'money' => ['required', ValidationRule::in([Goal::WHOLE, Goal::EARMARK, Goal::BY_HAND])],
            'account' => ['nullable', 'integer'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'emergency' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Enter a name for the goal, such as "Trip" or "New laptop".',
            'money.required' => 'Choose where its money is.',
            'target_months.integer' => 'Enter a whole number of months, from 1 to 99.',
            'target_months.min' => 'Enter a whole number of months, from 1 to 99.',
            'target_months.max' => 'Enter a whole number of months, from 1 to 99.',
            'target_date.date_format' => 'Choose the target date, or leave it empty.',
            'starts_on.date_format' => 'Choose the day it starts.',
        ]);

        $target = null;

        if (($data['target'] ?? '') !== '') {
            try {
                $target = AmountParser::parse((string) $data['target'])->abs();
            } catch (AmountException $e) {
                return back()->withInput()->withErrors(['target' => $e->getMessage()]);
            }
        }

        $emergency = (bool) ($data['emergency'] ?? false);

        if (! $emergency && $target === null) {
            return back()->withInput()->withErrors(['target' => 'Enter the target amount.']);
        }

        return [
            'name' => $data['name'],
            'target' => $target,
            'target_months' => $emergency && $target === null && isset($data['target_months']) ? (int) $data['target_months'] : null,
            'target_date' => $data['target_date'] ?? null,
            'money' => $data['money'],
            'account_id' => isset($data['account']) ? (int) $data['account'] : null,
            'is_emergency' => $emergency,
            'starts_on' => $data['starts_on'] ?? null,
        ];
    }

    /** For the entry form: a transfer's label. */
    public static function transferLabel(Transaction $t): string
    {
        $other = $t->peer?->account?->name;

        return ($t->amount_minor > 0 ? 'From '.($other ?? 'another account') : 'To '.($other ?? 'another account')).', '.Show::monthDay($t->date).', '.Money::ofMinor(abs($t->amount_minor))->format();
    }
}

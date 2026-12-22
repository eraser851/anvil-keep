<?php

namespace App\Http\Controllers;

use App\Balances\Lines;
use App\Budget\BudgetMonth;
use App\Budget\BudgetService;
use App\Categories\CategoryKind;
use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\BudgetMove;
use App\Models\Category;
use App\Models\RecurringItem;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Support\Month;
use App\Support\MonthRange;
use App\Support\Saving;
use App\Support\Show;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Budget (Keep 0.2, plan decisions V1 to V3; mockups budget, budget-setup,
 * budget-category, budget-envelope and budget-empty): the month's budget
 * against what was spent, setting a month up, a category's rollover month by
 * month, and envelope mode with "To assign" and moves.
 */
class BudgetController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly BudgetService $budget,
        private readonly HouseholdSettings $settings,
        private readonly RecurringService $recurring,
    ) {}

    public function index(Request $request): View
    {
        $month = $this->month($request);
        $today = DateOnly::today();
        $view = $this->budget->month($month);
        $data = [
            'month' => $month,
            'today' => $today,
            'current' => Month::of($today),
            'view' => $view,
            'envelopes' => $this->settings->envelopes(),
            'moneyIn' => $view->budgeted ? $this->moneyIn($view, $month, $today) : [],
        ];

        if (! $view->budgeted) {
            return view('budget.empty', $data);
        }

        if ($data['envelopes']) {
            $envelope = $this->budget->envelope($month);
            $out = $this->budget->categories()->filter(fn (Category $c): bool => $c->kind === CategoryKind::Out && ! $c->isRetired())->values();
            $over = $envelope->overspent()[0] ?? null;
            $richest = collect($envelope->lines)->filter(fn (array $l): bool => $l['available']->isPositive())->sortByDesc(fn (array $l): int => $l['available']->minor())->first();

            return view('budget.envelope', $data + [
                'envelope' => $envelope,
                'categories' => $out,
                'over' => $over,
                'moveFrom' => $over === null ? null : ($richest['category'] ?? null),
                'yearMoves' => BudgetMove::query()->with(['from.group', 'to.group'])->whereNotNull('from_category_id')
                    ->whereBetween('date', [substr($month, 0, 4).'-01-01', substr($month, 0, 4).'-12-31'])->orderByDesc('date')->orderByDesc('id')->get(),
            ]);
        }

        return view('budget.index', $data);
    }

    public function setup(Request $request, CategoryService $categories): View
    {
        $month = $this->month($request, Month::next(Month::current()));
        $start = in_array($request->query('start'), ['copy', 'average', 'blank'], true) ? $request->query('start') : 'copy';
        $previous = Month::previous($month);
        $now = $this->budget->amounts($month);
        $before = $this->budget->amounts($previous);
        $average = $this->budget->average($month);
        $out = $categories->choosable()->filter(fn (Category $c): bool => $c->kind === CategoryKind::Out)->values();
        $in = $categories->choosable()->filter(fn (Category $c): bool => $c->kind === CategoryKind::In)->values();
        $expected = $this->budget->amounts($month, CategoryKind::In);
        $shownIn = $in->filter(fn (Category $c): bool => isset($expected[$c->id]) || $c->name === 'Paycheck')->values();

        $values = [];

        foreach ($out as $category) {
            $amount = match ($start) {
                'average' => $average[$category->id] ?? Money::zero(),
                'blank' => null,
                default => $now[$category->id] ?? null,
            };
            $values[$category->id] = old('amount.'.$category->id, $amount === null || $amount->isZero() ? '' : $amount->toPlainString());
        }

        return view('budget.setup', [
            'month' => $month,
            'previous' => $previous,
            'start' => $start,
            'out' => $out,
            'in' => $shownIn,
            'values' => $values,
            'before' => $before,
            'average' => $average,
            'expected' => $expected,
            'rollover' => array_flip($this->budget->rolloverIds()),
            'mode' => $this->settings->budgetMode(),
            'paydays' => $this->paydays($month),
            'totals' => [
                'before' => Money::sum($before),
                'average' => Money::sum(array_intersect_key($average, array_flip($out->modelKeys()))),
                'now' => Money::sum($start === 'average' ? array_intersect_key($average, array_flip($out->modelKeys())) : ($start === 'blank' ? [] : $now)),
            ],
        ]);
    }

    public function saveSetup(Request $request, CategoryService $categories): RedirectResponse
    {
        $month = $this->month($request, Month::next(Month::current()));
        $amounts = [];
        $errors = [];

        foreach ($categories->choosable() as $category) {
            $text = trim((string) $request->input('amount.'.$category->id, ''));

            if (! $request->has('amount.'.$category->id)) {
                continue;
            }

            try {
                $amounts[$category->id] = $text === '' ? null : AmountParser::parse($text)->abs();
            } catch (AmountException $e) {
                $errors['amount.'.$category->id] = "{$category->name}: {$e->getMessage()}";
            }
        }

        if ($errors !== []) {
            return back()->withInput()->withErrors($errors + ['form' => 'Some amounts couldn\'t be read. They are marked below.']);
        }

        return $this->orBack(function () use ($request, $month, $amounts, $categories): RedirectResponse {
            // One save for the whole form: all of it, or none.
            Saving::run(function () use ($request, $month, $amounts, $categories): void {
                $this->budget->setAmounts($month, $amounts);
                $rolls = array_map('intval', (array) $request->input('rollover', []));

                foreach ($categories->choosable()->filter(fn (Category $c): bool => $c->kind === CategoryKind::Out) as $category) {
                    $this->budget->setRollover($category, in_array($category->id, $rolls, true));
                }

                if (in_array($request->input('mode'), [HouseholdSettings::CLASSIC, HouseholdSettings::ENVELOPE], true)) {
                    $this->budget->setMode((string) $request->input('mode'));
                }
            });

            return redirect()->route('budget', ['month' => $month])->with('status', 'Saved '.Month::label($month).'\'s budget.')
                ->with('status_detail', 'A month you don\'t set copies the month before, so it carries on until you change it.');
        });
    }

    public function category(Request $request, Category $category): View
    {
        $month = $this->month($request);
        $first = $this->budget->firstMonth();
        $history = [];

        // Every month from the first budget in one pass (Keep 0.3, W5), not each month worked out again.
        $months = $this->budget->months($first === null ? $month : min($first, $month), max($first ?? $month, $month));
        $view = $months[$month];

        if ($first !== null) {
            foreach ($months as $m => $budgetMonth) {
                $line = $m >= $first ? $budgetMonth->line($category->label()) : null;

                if ($line !== null) {
                    $history[$m] = $line;
                }
            }
        }

        [$from, $to] = [Month::first($month)->format('Y-m-d'), Month::last($month)->format('Y-m-d')];
        $transactions = Transaction::query()->with(['account', 'splits'])
            ->whereNull('transfer_peer_id')
            ->whereBetween('date', [$from, $to])
            ->where(fn ($q) => $q->where('category_id', $category->id)->orWhereHas('splits', fn ($l) => $l->where('category_id', $category->id)))
            ->orderBy('date')->orderBy('id')->get();

        return view('budget.category', [
            'category' => $category->load('group'),
            'month' => $month,
            'line' => $view->line($category->label()),
            'history' => $history,
            'transactions' => $transactions,
            'rollover' => in_array($category->id, $this->budget->rolloverIds(), true),
            'rolloverNames' => $this->budget->categories()->filter(fn (Category $c): bool => in_array($c->id, $this->budget->rolloverIds(), true))->map(fn (Category $c): string => $c->name)->values()->all(),
        ]);
    }

    public function rollover(Request $request, Category $category): RedirectResponse
    {
        $this->budget->setRollover($category, $request->boolean('rollover'));

        return redirect()->route('budget.category', [$category, 'month' => $this->month($request)])->with('status', $request->boolean('rollover')
            ? "{$category->name} now carries what is left, or overspent, into the next month."
            : "{$category->name} now starts each month fresh.");
    }

    public function move(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string'],
            'to' => ['required', 'integer'],
            'amount' => ['required', 'string', 'max:40'],
            'memo' => ['nullable', 'string', 'max:500'],
            'month' => ['nullable', 'string'],
        ], ['amount.required' => 'Enter the amount to move.', 'to.required' => 'Choose where the money goes.']);
        $month = $this->month($request);

        return $this->orBack(function () use ($data, $month): RedirectResponse {
            $from = $data['from'] === 'assign' ? null : Category::query()->findOrFail((int) $data['from']);
            $to = Category::query()->findOrFail((int) $data['to']);
            $amount = AmountParser::parse((string) $data['amount'])->abs();
            $today = DateOnly::today();
            $date = Month::of($today) === $month ? $today->format('Y-m-d') : Month::last($month)->format('Y-m-d');

            $this->budget->move($date, $from, $to, $amount, $data['memo'] ?? null);

            return redirect()->route('budget', ['month' => $month])->with('status', sprintf(
                'Moved %s from %s to %s.',
                $amount->formatUnsigned(),
                $from?->label() ?? 'To assign',
                $to->label(),
            ));
        });
    }

    // ---------------------------------------------------------------------

    /** The month asked for, within the months Keep shows (W5), or the default when none is. */
    private function month(Request $request, ?string $default = null): string
    {
        $month = (string) $request->input('month', '');

        return Month::isValid($month) ? MonthRange::orNotFound($month) : ($default ?? Month::current());
    }

    /**
     * The month's money in (VM1): each money-in category you expect, its
     * expected and received amounts ("three this month"; "Oct 1 and Oct 15;
     * one more on Oct 29", from the recurring income), then what came in that
     * you didn't expect.
     *
     * @return list<array{label: string, amount: Money, note: string|null}>
     */
    private function moneyIn(BudgetMonth $view, string $month, DateTimeInterface $today): array
    {
        $words = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five'];
        $plans = [];

        foreach ($this->recurring->active()->filter(fn (RecurringItem $i): bool => $i->kind === RecurringItem::INCOME && $i->category_id !== null) as $item) {
            foreach ($this->recurring->schedule($item, Month::first($month), Month::last($month)) as $date) {
                $plans[$item->category_id][] = $date;
            }
        }

        $rows = [];
        $expectedIds = [];
        [$first, $last] = [Month::first($month)->format('Y-m-d'), Month::last($month)->format('Y-m-d')];

        foreach ($view->income as $row) {
            $category = $row['category'];
            $expectedIds[] = $category->id;
            $dates = $plans[$category->id] ?? [];
            $coming = array_values(array_filter($dates, fn (CarbonImmutable $d): bool => $d->format('Y-m-d') > $today->format('Y-m-d')));
            $received = Transaction::query()->whereNull('transfer_peer_id')->where('category_id', $category->id)->whereBetween('date', [$first, $last])
                ->orderBy('date')->pluck('date')->map(fn ($d): string => Show::monthDay($d))->unique()->values()->all();

            $note = $received === [] ? '' : Show::list($received);

            if ($coming !== []) {
                $note .= ($note === '' ? '' : '; ').(count($coming) === 1 ? 'one more' : ($words[count($coming)] ?? count($coming)).' more').' on '.Show::list(array_map(fn (CarbonImmutable $d): string => Show::monthDay($d), $coming));
            }

            $rows[] = ['label' => $category->name.', expected', 'amount' => $row['expected'], 'note' => $dates === [] ? null : ($words[count($dates)] ?? count($dates)).' this month'];
            $rows[] = ['label' => $category->name.', received', 'amount' => $row['received'], 'note' => $note === '' ? null : $note];
        }

        $sums = app(Lines::class)->month($month);

        foreach ($this->budget->categories() as $category) {
            $net = $sums->of($category->id);

            if ($category->kind === CategoryKind::In && ! in_array($category->id, $expectedIds, true) && ! $net->isZero()) {
                $rows[] = ['label' => $category->name, 'amount' => $net, 'note' => 'not expected'];
            }
        }

        return $rows;
    }

    /** "Two paychecks: Nov 12 and Nov 26." for the setup page. */
    private function paydays(string $month): ?string
    {
        $dates = [];

        foreach ($this->recurring->active()->filter(fn (RecurringItem $i): bool => $i->kind === RecurringItem::INCOME && $i->category?->name === 'Paycheck') as $item) {
            $dates = [...$dates, ...$this->recurring->schedule($item, Month::first($month), Month::last($month))];
        }

        if ($dates === []) {
            return null;
        }

        $words = [1 => 'One paycheck', 2 => 'Two paychecks', 3 => 'Three paychecks', 4 => 'Four paychecks'];

        return ($words[count($dates)] ?? count($dates).' paychecks').': '.Show::list(array_map(fn (CarbonImmutable $d): string => Show::monthDay($d), $dates)).'.';
    }
}

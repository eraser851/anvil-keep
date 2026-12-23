<?php

namespace App\Budget;

use App\Balances\Lines;
use App\Balances\LineSums;
use App\Categories\CategoryKind;
use App\History\Action;
use App\History\History;
use App\Models\BudgetAmount;
use App\Models\BudgetMove;
use App\Models\BudgetRollover;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\People\Whose;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Month;
use App\Support\Saving;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Budgets (Keep 0.2, plan decisions V1 to V3; mockup questions VM1 to VM4).
 *
 * - An amount per money-out category, per month. A month you don't set copies
 *   the month before: a category's amount is the latest one set in or before
 *   the month. $0.00 is no amount. A money-in category's amount is what you
 *   expect to come in.
 * - "Spent" is the month's spending as Spending counts it (App\Balances\Lines):
 *   transfers out, refunds lowering their category, split lines each in their
 *   own category.
 * - Rollover, per category: what is left, or overspent, carries into the
 *   next month's available amount. Other categories start each month fresh.
 * - A category retired during a month keeps that month's amount and drops out
 *   from the next (VM4). Months before the first budget show actuals only.
 * - Envelope mode (a household setting): "To assign" is the month's money in
 *   (categorized money in only, split lines counted; VM3) plus what was not
 *   assigned last month, less what is assigned. Every category rolls over;
 *   money moved between categories, or assigned from To assign for one month,
 *   is recorded with its history. A retired category's money goes back to To
 *   assign in the month it drops out.
 * - Keep 0.3 (plan decision W5): the months' sums come from grouped queries
 *   over the whole stretch at once (App\Balances\Lines::byMonth), and the
 *   rollover is carried in one pass. A rollover category with money carried
 *   in stays in a month whose amount is $0.00: it starts from what it
 *   carried, and what is spent comes off it (fix A.10).
 */
final class BudgetService
{
    /** @var array<string, LineSums> by month, for one request's work */
    private array $sums = [];

    /** @var Collection<int, Category>|null every category, in group order */
    private ?Collection $categories = null;

    /** @var list<array{month: string, category_id: int, amount_minor: int}>|null every amount set, oldest month first */
    private ?array $amountRows = null;

    public function __construct(
        private readonly Lines $lines,
        private readonly HouseholdSettings $settings,
    ) {}

    /** The first month with a budget, or null when there is none yet. */
    public function firstMonth(): ?string
    {
        $month = BudgetAmount::query()->where('amount_minor', '>', 0)->min('month');

        return $month === null ? null : (string) $month;
    }

    /**
     * Each category's amount in a month (the latest set in or before it),
     * leaving out $0.00 and categories retired before the month.
     *
     * @return array<int, Money> category id => amount, in category order
     */
    public function amounts(string $month, ?CategoryKind $kind = CategoryKind::Out): array
    {
        $latest = [];

        foreach ($this->amountRows() as $row) {
            if ($row['month'] > $month) {
                break;
            }

            $latest[$row['category_id']] = $row['amount_minor'];
        }

        $amounts = [];

        foreach ($this->categories() as $category) {
            $cents = $latest[$category->id] ?? 0;

            if ($cents > 0 && ($kind === null || $category->kind === $kind) && self::inMonth($category, $month)) {
                $amounts[$category->id] = Money::ofMinor($cents);
            }
        }

        return $amounts;
    }

    /** @return list<int> the categories that roll over */
    public function rolloverIds(): array
    {
        return BudgetRollover::query()->pluck('category_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** A month's budget, classic (with rollover where it is on). */
    public function month(string $month): BudgetMonth
    {
        return $this->months($month, $month)[$month];
    }

    /**
     * What one Whose choice's accounts spent in the month's budgeted
     * categories (Keep 0.7, H6), by category id. The budget itself, what it
     * has and what rolls over stay the household's: there are no budgets per
     * person.
     *
     * @return array<int, Money>
     */
    public function spentBy(string $month, Whose $whose): array
    {
        $sums = $this->lines->month($month, null, $whose);
        $spent = [];

        foreach ($this->month($month)->lines as $line) {
            $spent[$line->category->id] = $sums->spent($line->category->id);
        }

        return $spent;
    }

    /**
     * Each month's budget from one month to another, both included, in one
     * pass from the first budget: the rollover is carried month by month
     * once, whatever the number of months (Keep 0.3, W5). The count of what
     * needs a category is worked out for the last month only.
     *
     * @return array<string, BudgetMonth>
     */
    public function months(string $from, string $to): array
    {
        Month::check($from);
        Month::check($to);
        $first = $this->firstMonth();
        $categories = $this->categories();
        $start = $first === null ? $from : min($first, $from);
        $this->prefetch($start, $to);
        $rollover = array_flip($this->rolloverIds());
        $carry = [];
        $result = [];

        foreach (Month::range($start, $to) as $month) {
            $sums = $this->sums($month);
            $wanted = $month >= $from;
            $budgeted = $first !== null && $month >= $first;

            if (! $wanted && ! $budgeted) {
                continue;
            }

            $amounts = $budgeted ? $this->amounts($month) : [];
            $lines = [];

            if ($budgeted) {
                foreach ($categories as $id => $category) {
                    $rolls = isset($rollover[$id]);
                    $carriedIn = $rolls ? ($carry[$id] ?? Money::zero()) : Money::zero();

                    // A category is in the month with an amount, or rolling over with money carried in.
                    if (! isset($amounts[$id]) && ($carriedIn->isZero() || $category->kind !== CategoryKind::Out || ! self::inMonth($category, $month))) {
                        continue;
                    }

                    $amount = $amounts[$id] ?? Money::zero();
                    $available = $amount->plus($carriedIn);
                    $spent = $sums->spent($id);
                    $lines[] = new BudgetLine($category, $amount, $rolls, $carriedIn, $available, $spent, $available->minus($spent));

                    if ($rolls) {
                        $carry[$id] = $available->minus($spent);
                    }
                }
            }

            if ($wanted) {
                $result[$month] = $this->budgetMonth($month, $budgeted, $lines, $sums, $month === $to);
            }
        }

        return $result;
    }

    /**
     * @param  list<BudgetLine>  $lines
     */
    private function budgetMonth(string $month, bool $budgeted, array $lines, LineSums $sums, bool $countNeeds): BudgetMonth
    {
        $categories = $this->categories();
        $actualsOut = [];

        foreach ($sums->byCategory as $id => $net) {
            $category = $categories[$id] ?? null;

            if ($category !== null && $category->kind === CategoryKind::Out) {
                $actualsOut[] = ['category' => $category, 'spent' => $net->negated()];
            }
        }

        usort($actualsOut, static fn (array $a, array $b): int => $b['spent']->compareTo($a['spent']) ?: strcmp($a['category']->label(), $b['category']->label()));
        $totalOut = Money::sum(array_map(static fn (array $a): Money => $a['spent'], $actualsOut))->plus($sums->uncategorizedOut);
        $needsCount = $countNeeds ? $this->needsCategoryCount($month) : 0;

        if (! $budgeted) {
            return new BudgetMonth($month, false, [], [], $sums->uncategorizedOut, $needsCount, [], $totalOut, $actualsOut);
        }

        $budgetedIds = array_flip(array_map(static fn (BudgetLine $l): int => $l->category->id, $lines));
        $notBudgeted = array_values(array_filter($actualsOut, static fn (array $a): bool => ! isset($budgetedIds[$a['category']->id]) && ! $a['spent']->isZero()));

        $income = [];

        foreach ($this->amounts($month, CategoryKind::In) as $id => $expected) {
            $income[] = ['category' => $categories[$id], 'expected' => $expected, 'received' => $sums->of($id)];
        }

        return new BudgetMonth($month, true, $lines, $notBudgeted, $sums->uncategorizedOut, $needsCount, $income, $totalOut, $actualsOut);
    }

    /** A month in envelope mode. */
    public function envelope(string $month): EnvelopeMonth
    {
        Month::check($month);
        $first = $this->firstMonth();
        $categories = $this->categories();

        if ($first === null || $month < $first) {
            $sums = $this->sums($month);
            $moneyIn = $this->moneyIn($sums);

            return new EnvelopeMonth($month, false, $moneyIn, $sums->uncategorizedIn, Money::zero(), Money::zero(), Money::zero(), Money::zero(), [], []);
        }

        $toAssign = Money::zero();
        /** @var array<int, Money> $available */
        $available = [];
        $result = null;
        $this->prefetch($first, $month);
        $allMoves = BudgetMove::query()->with(['from.group', 'to.group'])
            ->whereBetween('date', [Month::first($first)->format('Y-m-d'), Month::last($month)->format('Y-m-d')])
            ->orderBy('date')->orderBy('id')->get()
            ->groupBy(fn (BudgetMove $move): string => $move->date->format('Y-m'));

        foreach (Month::range($first, $month) as $m) {
            $sums = $this->sums($m);
            $moneyIn = $this->moneyIn($sums);
            $amounts = $this->amounts($m);
            $assign = $amounts;
            $moves = $allMoves[$m] ?? new Collection;
            $moved = [];

            foreach ($moves as $move) {
                if ($move->from_category_id === null) {
                    $assign[$move->to_category_id] = ($assign[$move->to_category_id] ?? Money::zero())->plus($move->amount());

                    continue;
                }

                $moved[$move->from_category_id] = ($moved[$move->from_category_id] ?? Money::zero())->minus($move->amount());
                $moved[$move->to_category_id] = ($moved[$move->to_category_id] ?? Money::zero())->plus($move->amount());
            }

            // A category that dropped out (retired) gives its money back to To assign.
            $returned = Money::zero();

            foreach (array_keys($available) as $id) {
                if (! isset($amounts[$id]) && isset($categories[$id]) && ! self::inMonth($categories[$id], $m)) {
                    $returned = $returned->plus($available[$id]);
                    unset($available[$id]);
                }
            }

            $assigned = Money::sum($assign);
            $carriedIn = $toAssign;
            $toAssign = $moneyIn->plus($carriedIn)->plus($returned)->minus($assigned);

            $spending = [];

            foreach ($sums->byCategory as $id => $net) {
                if (($categories[$id] ?? null)?->kind === CategoryKind::Out && ! $net->isZero()) {
                    $spending[$id] = $net->negated();
                }
            }

            $ids = array_unique([...array_keys($available), ...array_keys($assign), ...array_keys($moved), ...array_keys($spending)]);
            $lines = [];

            foreach ($this->categories() as $category) {
                if (! in_array($category->id, $ids, true)) {
                    continue;
                }

                $in = $available[$category->id] ?? Money::zero();
                $spent = $spending[$category->id] ?? Money::zero();
                $end = $in->plus($assign[$category->id] ?? Money::zero())->plus($moved[$category->id] ?? Money::zero())->minus($spent);
                $lines[] = [
                    'category' => $category,
                    'carriedIn' => $in,
                    'assigned' => $assign[$category->id] ?? Money::zero(),
                    'moved' => $moved[$category->id] ?? Money::zero(),
                    'spent' => $spent,
                    'available' => $end,
                ];
                $available[$category->id] = $end;
            }

            if ($m === $month) {
                $result = new EnvelopeMonth($m, true, $moneyIn, $sums->uncategorizedIn, $carriedIn, $returned, $assigned, $toAssign, $lines, $moves->all());
            }
        }

        return $result;
    }

    /**
     * The average of what was spent in each money-out category over the
     * months before one (three by default), rounded half up to the cent.
     *
     * @return array<int, Money> category id => average
     */
    public function average(string $beforeMonth, int $months = 3): array
    {
        $totals = [];

        for ($k = 1; $k <= $months; $k++) {
            foreach ($this->sums(Month::add($beforeMonth, -$k))->byCategory as $id => $net) {
                $totals[$id] = ($totals[$id] ?? Money::zero())->plus($net->negated());
            }
        }

        $averages = [];

        foreach ($this->categories() as $category) {
            if ($category->kind !== CategoryKind::Out) {
                continue;
            }

            $averages[$category->id] = Money::ofMinor(self::halfUp(($totals[$category->id] ?? Money::zero())->minor(), $months));
        }

        return $averages;
    }

    // ---------------------------------------------------------------------
    // Changes

    /**
     * Set amounts from a month on. Only the categories given change; null or
     * $0.00 means no amount.
     *
     * @param  array<int, Money|null>  $amounts  category id => amount
     */
    public function setAmounts(string $month, array $amounts): int
    {
        Month::check($month);

        return Saving::run(function () use ($month, $amounts): int {
            $this->categories = null;

            $before = [];
            $after = [];
            $categories = $this->categories();

            foreach ($amounts as $id => $amount) {
                $category = $categories[(int) $id] ?? throw new KeepException('That category no longer exists. Reload the page.');
                $cents = $amount === null ? 0 : $amount->minor();

                if ($cents < 0) {
                    throw new KeepException("Enter a budget for {$category->name} of zero or more.");
                }

                $current = BudgetAmount::query()->where('category_id', $category->id)->where('month', '<=', $month)->orderByDesc('month')->first();
                $row = BudgetAmount::query()->firstOrNew(['month' => $month, 'category_id' => $category->id]);

                if (! $row->exists && ($current?->amount_minor ?? 0) === $cents) {
                    continue;
                }

                if ($row->exists && $row->amount_minor === $cents) {
                    continue;
                }

                $before[$category->label()] = $current === null ? null : Money::ofMinor($current->amount_minor)->toPlainString();
                $row->amount_minor = $cents;
                $row->save();
                $after[$category->label()] = Money::ofMinor($cents)->toPlainString();
            }

            if ($after !== []) {
                History::record(Action::BUDGET_SET, 'budget', null, ['month' => $month, 'amounts' => $before], ['month' => $month, 'amounts' => $after]);
            }

            $this->sums = [];
            $this->amountRows = null;

            return count($after);
        });
    }

    public function setRollover(Category $category, bool $on): void
    {
        Saving::run(function () use ($category, $on): void {
            $exists = BudgetRollover::query()->where('category_id', $category->id)->exists();

            if ($exists === $on) {
                return;
            }

            $category->refresh();
            $on
                ? BudgetRollover::query()->create(['category_id' => $category->id])
                : BudgetRollover::query()->where('category_id', $category->id)->delete();

            History::record(Action::BUDGET_ROLLOVER, 'category', $category->id, ['rollover' => $exists], ['rollover' => $on, 'category' => $category->label()]);
        });
    }

    public function setMode(string $mode): void
    {
        Saving::run(function () use ($mode): void {
            $before = $this->settings->budgetMode();
            $this->settings->setBudgetMode($mode);
            $after = $this->settings->budgetMode();

            if ($before !== $after) {
                History::record(Action::BUDGET_MODE, 'budget', null, ['mode' => $before], ['mode' => $after]);
            }
        });
    }

    /**
     * Move money in envelope mode: from one category to another, or from To
     * assign (no from category) to a category for the move's month.
     */
    public function move(DateTimeInterface|string $date, ?Category $from, Category $to, Money $amount, ?string $memo = null): BudgetMove
    {
        if (! $amount->isPositive()) {
            throw new KeepException('Enter the amount to move, more than zero.');
        }

        if ($from !== null && $from->is($to)) {
            throw new KeepException('Choose two different categories.');
        }

        if ($to->kind !== CategoryKind::Out || ($from !== null && $from->kind !== CategoryKind::Out)) {
            throw new KeepException('Money moves between money-out categories.');
        }

        return DB::transaction(function () use ($date, $from, $to, $amount, $memo): BudgetMove {
            $move = BudgetMove::query()->create([
                'date' => DateOnly::text($date),
                'from_category_id' => $from?->id,
                'to_category_id' => $to->id,
                'amount_minor' => $amount->minor(),
                'memo' => trim((string) $memo) === '' ? null : trim((string) $memo),
                'user_id' => auth()->id(),
            ]);

            History::record(Action::BUDGET_MOVED, 'budget_move', $move->id, null, [
                'date' => $move->date->format('Y-m-d'),
                'from' => $from?->label(),
                'to' => $to->label(),
                'amount' => $amount->toPlainString(),
                'memo' => $move->memo,
            ]);

            $this->sums = [];

            return $move;
        });
    }

    // ---------------------------------------------------------------------

    /** Whether a category is still in a month's budget: not retired, or retired in that month or later. */
    public static function inMonth(Category $category, string $month): bool
    {
        return $category->retired_at === null || $month <= $category->retired_at->format('Y-m');
    }

    /** @return Collection<int, Category> keyed by id, in group order */
    public function categories(): Collection
    {
        return $this->categories ??= Category::query()
            ->with('group')
            ->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->orderBy('category_groups.position')
            ->orderBy('categories.position')
            ->orderBy('categories.id')
            ->select('categories.*')
            ->get()
            ->keyBy('id');
    }

    private function sums(string $month): LineSums
    {
        return $this->sums[$month] ??= $this->lines->month($month);
    }

    /** The sums of a stretch of months, from grouped queries, kept for this request's work. */
    private function prefetch(string $from, string $to): void
    {
        $missing = array_filter(Month::range($from, $to), fn (string $m): bool => ! isset($this->sums[$m]));

        if (count($missing) > 1) {
            $this->sums = $this->lines->byMonth(min($missing), max($missing)) + $this->sums;
        }
    }

    /** @return list<array{month: string, category_id: int, amount_minor: int}> */
    private function amountRows(): array
    {
        return $this->amountRows ??= BudgetAmount::query()->orderBy('month')->orderBy('id')->get(['month', 'category_id', 'amount_minor'])
            ->map(fn (BudgetAmount $row): array => ['month' => (string) $row->month, 'category_id' => (int) $row->category_id, 'amount_minor' => (int) $row->amount_minor])
            ->all();
    }

    /** The month's categorized money in (VM3: money that needs a category isn't counted). */
    private function moneyIn(LineSums $sums): Money
    {
        $in = Money::zero();
        $categories = $this->categories();

        foreach ($sums->byCategory as $id => $net) {
            if (($categories[$id] ?? null)?->kind === CategoryKind::In) {
                $in = $in->plus($net);
            }
        }

        return $in;
    }

    private function needsCategoryCount(string $month): int
    {
        return Transaction::query()
            ->needingCategory()
            ->whereBetween('date', [Month::first($month)->format('Y-m-d'), Month::last($month)->format('Y-m-d')])
            ->count();
    }

    /** A whole number of cents divided, rounded half up (away from zero). */
    public static function halfUp(int $sum, int $count): int
    {
        $sign = $sum < 0 ? -1 : 1;

        return $sign * intdiv(2 * abs($sum) + $count, 2 * $count);
    }
}

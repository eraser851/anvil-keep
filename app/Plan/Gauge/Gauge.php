<?php

namespace App\Plan\Gauge;

use App\Accounts\AccountKind;
use App\Balances\Lines;
use App\Budget\BudgetService;
use App\Categories\CategoryKind;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringItem;
use App\Models\RecurringOccurrence;
use App\Models\Transaction;
use App\Money\Money;
use App\Plan\Goals\Goals;
use App\Recurring\RecurringService;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Month;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The emergency-fund gauge (Keep 0.4, plan section B, decision X4): how many
 * months of essential spending the emergency money would cover.
 *
 * - The emergency money is what the goal marked "emergency fund" holds.
 * - Essential spending is money out in the categories marked essential,
 *   counted as Spending counts it (App\Balances\Lines: split lines in their
 *   own category, a refund lowering its category, transfers left out), plus
 *   the transfers into loan accounts that paid a loan's recurring item, dated
 *   by the loan's side (a loan payment is a transfer and never shows as
 *   spending). Card payments are not added: a card's spending is already in
 *   its categories.
 * - The monthly figure is the average of the last 6 complete months (the
 *   current month never counts), half up to the cent; with fewer since the
 *   first transaction, of the months there are; under 3, none (a typed figure
 *   can stand in). Or, as an option, this month's budget in the essential
 *   categories plus the loans' payment items.
 * - Months covered = the money over the monthly figure, rounded down to one
 *   decimal, so it is never overstated; 0.0 for no money; no number when the
 *   monthly figure is zero.
 * - The target is the person's own, in months; there is no default.
 */
final class Gauge
{
    public const SOURCE = 'gauge_source';

    public const TYPED = 'gauge_typed';

    public const TYPED_ON = 'gauge_typed_on';

    /** Set when the essential categories are first saved: until then the suggested set is offered. */
    public const ESSENTIALS_SAVED = 'gauge_essentials_saved';

    public const HISTORY = 'history';

    public const BUDGET = 'budget';

    public const TYPED_SOURCE = 'typed';

    /** The suggested set, offered ticked on first use (nothing is marked until it is saved). */
    public const SUGGESTED = [
        'Home' => ['Rent or mortgage'],
        'Bills' => ['Utilities', 'Internet', 'Phone', 'Insurance'],
        'Food' => ['Groceries'],
        'Transportation' => ['Fuel', 'Transit', 'Car maintenance'],
        'Health' => ['Pharmacy', 'Doctor'],
        'Kids' => ['Childcare', 'School'],
    ];

    public function __construct(
        private readonly Goals $goals,
        private readonly Lines $lines,
        private readonly HouseholdSettings $settings,
        private readonly BudgetService $budget,
        private readonly RecurringService $recurring,
    ) {}

    public function figures(string $today): GaugeFigures
    {
        $goal = $this->goals->emergency();
        $money = $goal === null ? Money::zero() : $this->goals->savedOn($goal, $today);
        $source = $this->source();
        $typed = $this->typed();
        $typedOn = $this->settings->get(self::TYPED_ON);

        $available = $this->monthsAvailable($today);
        $count = min(6, $available);
        $rows = $count >= 3 ? $this->rows($today, $count) : [];
        $sum = Money::sum(array_column($rows, 'essential'));
        $history = $count >= 3 ? Money::ofMinor(BudgetService::halfUp($sum->minor(), $count)) : null;
        $budget = $this->fromBudget($today);

        $monthly = match ($source) {
            self::TYPED_SOURCE => $typed,
            self::BUDGET => $budget,
            default => $history,
        };

        if ($source === self::TYPED_SOURCE && $typed === null) {
            $source = self::HISTORY;
            $monthly = $history;
        }

        $state = match (true) {
            $goal === null => GaugeFigures::NO_GOAL,
            ! $this->essentialsSaved() => GaugeFigures::FIRST_USE,
            $monthly === null => GaugeFigures::SHORT_HISTORY,
            $monthly->isZero() || $monthly->isNegative() => GaugeFigures::NO_ESSENTIAL,
            default => GaugeFigures::READY,
        };

        $tenths = $state === GaugeFigures::READY ? self::tenthsOf($money, $monthly) : null;
        $targetMonths = $goal?->target_minor === null ? $goal?->target_months : null;
        $targetAmount = null;
        $targetTenths = null;

        if ($goal !== null && $state === GaugeFigures::READY) {
            $targetAmount = $this->goals->target($goal, $monthly);

            if ($targetMonths !== null) {
                $targetTenths = $targetMonths * 10;
            } elseif ($targetAmount !== null) {
                $targetTenths = self::tenthsOf($targetAmount, $monthly);
            }
        }

        return new GaugeFigures(
            state: $state,
            goal: $goal,
            money: $money,
            source: $source,
            monthly: $monthly,
            historyMonthly: $history,
            historyMonths: $count >= 3 ? $count : 0,
            monthsAvailable: $available,
            rows: $rows,
            sum: $sum,
            tenths: $tenths,
            targetMonths: $targetMonths,
            targetAmount: $targetAmount,
            targetTenths: $targetTenths,
            typed: $typed,
            typedOn: $typedOn,
            budgetMonthly: $budget,
        );
    }

    /** Months covered in tenths, rounded down; 0 for no money. */
    public static function tenthsOf(Money $money, Money $monthly): int
    {
        if (! $money->isPositive() || ! $monthly->isPositive()) {
            return 0;
        }

        return BigInteger::of($money->minor())->multipliedBy(10)->dividedBy($monthly->minor(), RoundingMode::Down)->toInt();
    }

    /**
     * The complete months since the first transaction's month, up to last month
     * (the month of the first transaction counts as one).
     */
    public function monthsAvailable(string $today): int
    {
        $first = Transaction::query()->min('date');

        if ($first === null) {
            return 0;
        }

        $index = static fn (string $m): int => (int) substr($m, 0, 4) * 12 + (int) substr($m, 5, 2) - 1;

        return max(0, $index(Month::of($today)) - $index(substr((string) $first, 0, 7)));
    }

    /**
     * The months behind the history figure, oldest first: each essential
     * category's money out, the loans' payments, and the month's essential total.
     *
     * @return list<array{month: string, categories: array<int, Money>, loans: Money, loan_rows: list<array{date: string, amount: Money, item: string, account: string}>, essential: Money}>
     */
    public function rows(string $today, int $count = 6): array
    {
        $current = Month::of($today);
        $from = Month::add($current, -$count);
        $to = Month::add($current, -1);
        $essential = $this->essentialCategories();
        $byMonth = $this->lines->byMonth($from, $to);
        $loans = $this->loanPayments(Month::first($from)->format('Y-m-d'), Month::last($to)->format('Y-m-d'));
        $rows = [];

        foreach ($byMonth as $month => $sums) {
            $categories = [];

            foreach ($essential as $category) {
                $categories[$category->id] = $sums->spent($category->id);
            }

            $loanRows = array_values(array_filter($loans, static fn (array $r): bool => substr($r['date'], 0, 7) === $month));
            $loanTotal = Money::sum(array_column($loanRows, 'amount'));
            $rows[] = ['month' => $month, 'categories' => $categories, 'loans' => $loanTotal, 'loan_rows' => $loanRows, 'essential' => Money::sum($categories)->plus($loanTotal)];
        }

        return $rows;
    }

    /**
     * The transfers into loan accounts that paid a loan's recurring item:
     * the loan's side, with the item. A payment is the item's (its transfer
     * linked to one of the item's expected dates), or, for one never linked,
     * a transfer from the item's account into the loan.
     *
     * @return list<array{date: string, amount: Money, item: string, account: string}>
     */
    public function loanPayments(string $from, string $to): array
    {
        $loans = Account::query()->where('kind', AccountKind::Loan->value)->get()->keyBy('id');

        if ($loans->isEmpty()) {
            return [];
        }

        $items = RecurringItem::query()->whereIn('transfer_account_id', $loans->modelKeys())->orderBy('id')->get();

        if ($items->isEmpty()) {
            return [];
        }

        $linked = RecurringOccurrence::query()->whereIn('recurring_item_id', $items->modelKeys())->whereNotNull('transaction_id')->pluck('recurring_item_id', 'transaction_id');
        $rows = [];

        $sides = Transaction::query()->with('peer')->whereIn('account_id', $loans->modelKeys())->whereNotNull('transfer_peer_id')
            ->where('amount_minor', '>', 0)->whereBetween('date', [$from, $to])->orderBy('date')->orderBy('id')->get();

        foreach ($sides as $side) {
            $payer = $side->peer;

            if ($payer === null) {
                continue;
            }

            $item = isset($linked[$payer->id]) ? $items->firstWhere('id', $linked[$payer->id]) : null;
            $item ??= $items->first(fn (RecurringItem $i): bool => (int) $i->account_id === (int) $payer->account_id && (int) $i->transfer_account_id === (int) $side->account_id);

            if ($item === null || (int) $item->transfer_account_id !== (int) $side->account_id) {
                continue;
            }

            $rows[] = ['date' => $side->date->format('Y-m-d'), 'amount' => $side->amount(), 'item' => $item->name, 'account' => $loans[$side->account_id]->name];
        }

        return $rows;
    }

    /**
     * This month's budget in the essential categories, plus the loans'
     * payment items for their dates this month that are paid or still
     * expected (an item that starts later doesn't count yet).
     */
    public function fromBudget(string $today): Money
    {
        $month = Month::of($today);
        $amounts = $this->budget->amounts($month);
        $total = Money::zero();

        foreach ($this->essentialCategories() as $category) {
            $total = $total->plus($amounts[$category->id] ?? Money::zero());
        }

        $loanIds = Account::query()->where('kind', AccountKind::Loan->value)->pluck('id')->all();

        foreach (RecurringItem::query()->where('status', RecurringItem::ACTIVE)->whereIn('transfer_account_id', $loanIds)->get() as $item) {
            $paid = RecurringOccurrence::query()->where('recurring_item_id', $item->id)->whereNotNull('transaction_id')->pluck('due_date')->map(fn ($d) => DateOnly::text($d))->flip();

            foreach ($this->recurring->schedule($item, Month::first($month), Month::last($month)) as $date) {
                $day = $date->format('Y-m-d');

                if (isset($paid[$day]) || ($item->next_date !== null && $day >= $item->next_date->format('Y-m-d'))) {
                    $total = $total->plus($item->amount()->abs());
                }
            }
        }

        return $total;
    }

    /** @return Collection<int, Category> the essential money-out categories, in group order */
    public function essentialCategories(): Collection
    {
        return Category::query()->with('group')->where('categories.essential', true)->where('categories.kind', CategoryKind::Out->value)
            ->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->orderBy('category_groups.position')->orderBy('categories.position')->orderBy('categories.id')
            ->select('categories.*')->get();
    }

    /** Whether the essential categories have been saved once (or any is marked). */
    public function essentialsSaved(): bool
    {
        return $this->settings->get(self::ESSENTIALS_SAVED) !== null || Category::query()->where('essential', true)->exists();
    }

    /**
     * Mark exactly these categories essential (the rest not). Saving is what
     * marks them: nothing is marked before.
     *
     * @param  list<int>  $ids
     */
    public function saveEssentials(array $ids): int
    {
        return DB::transaction(function () use ($ids): int {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $valid = Category::query()->whereIn('id', $ids)->where('kind', CategoryKind::Out->value)->pluck('id')->all();
            $before = Category::query()->where('essential', true)->orderBy('id')->pluck('id')->all();
            Category::query()->where('essential', true)->whereNotIn('id', $valid)->update(['essential' => false]);
            Category::query()->whereIn('id', $valid)->update(['essential' => true]);
            $this->settings->set(self::ESSENTIALS_SAVED, DateOnly::today()->format('Y-m-d'));
            sort($valid);
            History::record(Action::ESSENTIALS_SAVED, 'category', null, ['essential' => $before], ['essential' => $valid]);

            return count($valid);
        });
    }

    /** The suggested set's ids among the categories there are (by group and name). */
    public function suggestedIds(): array
    {
        $ids = [];

        foreach (Category::query()->with('group')->where('kind', CategoryKind::Out->value)->whereNull('retired_at')->get() as $category) {
            if (in_array($category->name, self::SUGGESTED[$category->group->name] ?? [], true)) {
                $ids[] = $category->id;
            }
        }

        return $ids;
    }

    public function source(): string
    {
        $source = $this->settings->get(self::SOURCE);

        return in_array($source, [self::BUDGET, self::TYPED_SOURCE], true) ? $source : self::HISTORY;
    }

    public function typed(): ?Money
    {
        $value = $this->settings->get(self::TYPED);

        return $value === null || $value === '' || preg_match('/^\d+$/', $value) !== 1 ? null : Money::ofMinor((int) $value);
    }

    /**
     * The source and a typed figure, and the emergency fund's target in months
     * (null for none: there is no default).
     */
    public function saveSettings(string $source, ?Money $typed, ?int $targetMonths): void
    {
        if (! in_array($source, [self::HISTORY, self::BUDGET, self::TYPED_SOURCE], true)) {
            throw new KeepException('Choose where the monthly figure comes from.');
        }

        if ($typed !== null && ! $typed->isPositive()) {
            throw new KeepException('Enter a monthly figure above zero.');
        }

        if ($source === self::TYPED_SOURCE && $typed === null && $this->typed() === null) {
            throw new KeepException('Enter the monthly figure to use.');
        }

        if ($targetMonths !== null && ($targetMonths < 1 || $targetMonths > 99)) {
            throw new KeepException('Enter a whole number of months, from 1 to 99.');
        }

        DB::transaction(function () use ($source, $typed, $targetMonths): void {
            $before = ['source' => $this->source(), 'typed' => $this->typed()?->toPlainString()];
            $this->settings->set(self::SOURCE, $source);

            if ($typed !== null && ($this->typed() === null || ! $typed->equals($this->typed()))) {
                $this->settings->set(self::TYPED, (string) $typed->minor());
                $this->settings->set(self::TYPED_ON, DateOnly::today()->format('Y-m-d'));
            }

            $goal = $this->goals->emergency();

            if ($goal !== null && $goal->target_months !== $targetMonths) {
                $old = $goal->target_months;
                $goal->target_months = $targetMonths;

                if ($targetMonths !== null) {
                    $goal->target_minor = null;
                }

                $goal->save();
                History::record(Action::GOAL_EDITED, 'goal', $goal->id, ['target_months' => $old], ['target_months' => $targetMonths]);
            }

            History::record(Action::GAUGE_SETTINGS, 'goal', $goal?->id, $before, ['source' => $source, 'typed' => $this->typed()?->toPlainString()]);
        });
    }
}

<?php

namespace App\Plan\Goals;

use App\Balances\Balances;
use App\Models\Account;
use App\Models\Goal;
use App\Models\GoalEntry;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\Month;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Savings goals worked out (Keep 0.4, plan section A; decisions X2 and X3):
 * what each holds on a day, its figures, and whether an account's earmarks
 * add up to more than it holds.
 *
 * - A whole-account goal holds the account's balance at the end of the day
 *   (nothing before the account opened); an earmarked or by-hand goal holds
 *   the sum of its entries up to and including the day.
 * - Over-earmarked: an account whose earmarks add up to more than its
 *   balance, checked against every day's balance. Keep says so and never
 *   moves or cuts an earmark.
 *
 * Every figure is whole cents, with brick/math for each division: up to the
 * cent for the amount needed a month, half up for the pace, down for the
 * percentage.
 */
final class Goals
{
    public function __construct(private readonly Balances $balances) {}

    /** @return Collection<int, Goal> the goals that are not archived, in their order */
    public function current(): Collection
    {
        return Goal::query()->with('account')->where('status', '!=', Goal::ARCHIVED)->orderBy('position')->orderBy('id')->get();
    }

    /** The goal marked as the emergency fund, if one is (and not archived). */
    public function emergency(): ?Goal
    {
        return Goal::query()->with('account')->where('is_emergency', true)->where('status', '!=', Goal::ARCHIVED)->orderBy('id')->first();
    }

    /** What a goal holds at the end of a day. */
    public function savedOn(Goal $goal, string $day): Money
    {
        if ($goal->isWhole()) {
            return $goal->account === null ? Money::zero() : ($this->balances->on($goal->account, $day) ?? Money::zero());
        }

        $sum = GoalEntry::query()->where('goal_id', $goal->id)->where('date', '<=', $day)->sum('amount_minor');

        return Balances::cents($sum);
    }

    /**
     * A goal's figures on a day.
     *
     * @param  Money|null  $emergencyMonthly  the gauge's monthly figure, for an emergency fund whose target is in months
     */
    public function figures(Goal $goal, string $today, ?Money $emergencyMonthly = null): GoalFigures
    {
        $saved = $this->savedOn($goal, $today);
        $target = $this->target($goal, $emergencyMonthly);
        $left = $target === null ? null : ($saved->compareTo($target) >= 0 ? Money::zero() : $target->minus($saved));

        $monthsLeft = null;
        $needed = null;
        $passed = false;

        if ($goal->target_date !== null && $left !== null) {
            $months = self::monthsLeft($today, $goal->target_date->format('Y-m-d'));

            if ($months === null) {
                $passed = true;
            } else {
                $monthsLeft = $months;
                $needed = Money::ofMinor(BigInteger::of($left->minor())->dividedBy($months, RoundingMode::Up));
            }
        } elseif ($goal->target_date !== null) {
            $passed = self::monthsLeft($today, $goal->target_date->format('Y-m-d')) === null;
        }

        // The pace: the last 3 complete months, from the month end before them to the last of them.
        $thisMonth = Month::of($today);
        $paceMonths = [Month::add($thisMonth, -3), Month::add($thisMonth, -2), Month::add($thisMonth, -1)];
        $from = $this->savedOn($goal, Month::last(Month::add($thisMonth, -4))->format('Y-m-d'));
        $to = $this->savedOn($goal, Month::last(Month::add($thisMonth, -1))->format('Y-m-d'));
        $pace = Money::ofMinor(BigInteger::of($to->minus($from)->minor())->dividedBy(3, RoundingMode::HalfUp));
        $about = $pace->isPositive() && $left !== null && $left->isPositive()
            ? BigInteger::of($left->minor())->dividedBy($pace->minor(), RoundingMode::Up)->toInt()
            : null;

        return new GoalFigures(
            goal: $goal,
            today: $today,
            saved: $saved,
            target: $target,
            left: $left,
            percent: self::percent($saved, $target),
            reachedOffered: $target !== null && $saved->compareTo($target) >= 0,
            monthsLeft: $monthsLeft,
            needed: $needed,
            datePassed: $passed,
            paceMonths: $paceMonths,
            paceFrom: $from,
            paceTo: $to,
            pace: $pace,
            aboutMonths: $about,
            series: $this->series($goal, $today, $saved),
        );
    }

    /** The goal's target: its amount, or for the emergency fund its months of the gauge's monthly figure. */
    public function target(Goal $goal, ?Money $emergencyMonthly = null): ?Money
    {
        if ($goal->target_minor !== null) {
            return $goal->target();
        }

        if ($goal->is_emergency && $goal->target_months !== null && $emergencyMonthly !== null && $emergencyMonthly->isPositive()) {
            return Money::ofMinor(BigInteger::of($emergencyMonthly->minor())->multipliedBy($goal->target_months));
        }

        return null;
    }

    /**
     * The months from next month to the target's month, both counted, at
     * least 1 (a target this month gives 1); null once the date has passed.
     */
    public static function monthsLeft(string $today, string $targetDate): ?int
    {
        if ($targetDate < $today) {
            return null;
        }

        return max(1, self::index(substr($targetDate, 0, 7)) - self::index(substr($today, 0, 7)));
    }

    /** Whole percent of a target, rounded down, never above 100; 0 for nothing saved; null with no target. */
    public static function percent(Money $saved, ?Money $target): ?int
    {
        if ($target === null || ! $target->isPositive()) {
            return null;
        }

        if (! $saved->isPositive()) {
            return 0;
        }

        return min(100, BigInteger::of($saved->minor())->multipliedBy(100)->dividedBy($target->minor(), RoundingMode::Down)->toInt());
    }

    /**
     * Saved at each month end from the start's month, then today.
     *
     * @return list<array{date: string, saved: Money, today: bool, short: Money|null}>
     */
    private function series(Goal $goal, string $today, Money $saved): array
    {
        $series = [];
        $short = $goal->isEarmark() && $goal->account !== null ? $this->shortDays($goal->account, $goal->starts_on->format('Y-m-d'), $today) : [];

        for ($month = Month::of($goal->starts_on); Month::last($month)->format('Y-m-d') < $today; $month = Month::next($month)) {
            $end = Month::last($month)->format('Y-m-d');
            $series[] = ['date' => $end, 'saved' => $this->savedOn($goal, $end), 'today' => false, 'short' => $short[$end] ?? null];
        }

        $series[] = ['date' => $today, 'saved' => $saved, 'today' => true, 'short' => $short[$today] ?? null];

        return $series;
    }

    // ---------------------------------------------------------------------
    // Earmarks

    /** @return Collection<int, Goal> the goals earmarked in an account (not archived) */
    public function earmarkGoals(Account $account): Collection
    {
        return Goal::query()->where('account_id', $account->id)->where('money', Goal::EARMARK)->where('status', '!=', Goal::ARCHIVED)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * An account's earmarks on a day: its balance, each goal's earmark, their
     * sum, what is not earmarked, and how much it is short (zero when covered).
     *
     * @return array{balance: Money, earmarks: Money, per: list<array{goal: Goal, amount: Money}>, free: Money, short: Money}
     */
    public function earmarks(Account $account, string $day): array
    {
        $balance = $this->balances->on($account, $day) ?? Money::zero();
        $per = [];

        foreach ($this->earmarkGoals($account) as $goal) {
            $per[] = ['goal' => $goal, 'amount' => $this->savedOn($goal, $day)];
        }

        $sum = Money::sum(array_column($per, 'amount'));

        return ['balance' => $balance, 'earmarks' => $sum, 'per' => $per, 'free' => $balance->minus($sum), 'short' => $sum->compareTo($balance) > 0 ? $sum->minus($balance) : Money::zero()];
    }

    /**
     * Every day an account's earmarks were more than its balance, from one day
     * to another, both included: day => how much it was short. Worked from the
     * account's transactions and the entries day by day, so no day is missed.
     *
     * @return array<string, Money>
     */
    public function shortDays(Account $account, string $from, string $to): array
    {
        $goals = $this->earmarkGoals($account);

        if ($goals->isEmpty()) {
            return [];
        }

        $balance = ($this->balances->on($account, DateOnly::parse($from)->subDay()->format('Y-m-d')) ?? Money::zero())->minor();
        $marks = (int) GoalEntry::query()->whereIn('goal_id', $goals->modelKeys())->where('date', '<', $from)->sum('amount_minor');

        $moves = [];
        $opening = $account->opening_date->format('Y-m-d');

        if ($opening >= $from && $opening <= $to) {
            $moves[$opening] = ($moves[$opening] ?? 0) + $account->opening_balance_minor;
        }

        foreach (Transaction::query()->toBase()->where('account_id', $account->id)->whereBetween('date', [$from, $to])->groupBy('date')->selectRaw('date, sum(amount_minor) as total')->get() as $row) {
            $day = substr((string) $row->date, 0, 10);
            $moves[$day] = ($moves[$day] ?? 0) + Balances::cents($row->total)->minor();
        }

        $entries = [];

        foreach (GoalEntry::query()->toBase()->whereIn('goal_id', $goals->modelKeys())->whereBetween('date', [$from, $to])->groupBy('date')->selectRaw('date, sum(amount_minor) as total')->get() as $row) {
            $entries[substr((string) $row->date, 0, 10)] = Balances::cents($row->total)->minor();
        }

        $short = [];

        for ($day = DateOnly::parse($from); $day->format('Y-m-d') <= $to; $day = $day->addDay()) {
            $text = $day->format('Y-m-d');
            $balance += $moves[$text] ?? 0;
            $marks += $entries[$text] ?? 0;

            if ($marks > $balance) {
                $short[$text] = Money::ofMinor($marks - $balance);
            }
        }

        return $short;
    }

    private static function index(string $month): int
    {
        return (int) substr($month, 0, 4) * 12 + (int) substr($month, 5, 2) - 1;
    }
}

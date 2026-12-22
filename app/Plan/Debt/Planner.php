<?php

namespace App\Plan\Debt;

use App\Accounts\AccountKind;
use App\Balances\Balances;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\DebtPlan;
use App\Models\DebtPlanDebt;
use App\Models\DebtTerm;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\KeepException;
use App\Support\Saving;
use App\Support\Show;
use InvalidArgumentException;

/**
 * The debt planner on Keep's own data (Keep 0.4, plan section D, X10 to
 * X12): which accounts are debts, their terms, a plan worked out before it
 * is kept (App\Plan\Debt\Draft), keeping one to track, and a kept plan's
 * schedule from its own snapshot. The arithmetic is App\Plan\Debt\Schedule;
 * nothing here says which order to choose.
 *
 * - A debt is a loan or a credit-card account, not archived, owing money at
 *   the end of today. Only a debt with terms can be in a plan.
 * - A plan starts on a day up to today, from each debt's balance at the end
 *   of that day; what happens between that day and month 1 (the first full
 *   month after it) is neither scheduled nor tracked.
 * - The monthly amount is month 1's minimums plus the extra amount, fixed;
 *   the order is fixed at the start. A kept plan's schedule is worked from
 *   its stored start balances and terms in its stored order, so it never
 *   changes when later transactions arrive.
 * - One plan is active at a time. Keeping another archives it: kept,
 *   read-only, and listed.
 */
final class Planner
{
    public function __construct(private readonly Balances $balances) {}

    /** @return list<AccountKind> the kinds of account that can be a debt */
    public static function kinds(): array
    {
        return [AccountKind::Credit, AccountKind::Loan];
    }

    public static function isDebtKind(Account $account): bool
    {
        return in_array($account->kind, self::kinds(), true);
    }

    /** "Snowball", "Avalanche", "Your own order". */
    public static function orderLabel(Order $order): string
    {
        return match ($order) {
            Order::Snowball => 'Snowball',
            Order::Avalanche => 'Avalanche',
            Order::Custom => 'Your own order',
        };
    }

    /**
     * The debts owed at the end of today, oldest account first, each with
     * its terms when they are typed.
     *
     * @return list<array{account: Account, owed: Money, terms: Terms|null}>
     */
    public function owedToday(string $today): array
    {
        $accounts = Account::query()->whereIn('kind', array_map(static fn (AccountKind $k): string => $k->value, self::kinds()))
            ->whereNull('archived_at')->orderBy('id')->get();
        $terms = DebtTerm::query()->whereIn('account_id', $accounts->modelKeys())->get()->keyBy('account_id');
        $out = [];

        foreach ($accounts as $account) {
            $balance = $this->balances->on($account, $today);

            if ($balance === null || ! $balance->isNegative()) {
                continue;
            }

            $out[] = ['account' => $account, 'owed' => $balance->negated(), 'terms' => $terms->get($account->id)?->terms()];
        }

        return $out;
    }

    public function termsOf(Account $account): ?Terms
    {
        return DebtTerm::query()->where('account_id', $account->id)->first()?->terms();
    }

    /** Type or change a debt's terms. The history keeps what changed, on the account. */
    public function saveTerms(Account $account, Terms $terms): void
    {
        Saving::run(function () use ($account, $terms): void {
            if (! self::isDebtKind($account->refresh())) {
                throw new KeepException('Terms are for a loan or a credit card.');
            }

            $row = DebtTerm::query()->firstOrNew(['account_id' => $account->id]);
            $before = $row->exists ? $row->terms()->columns() : null;
            $after = $terms->columns();
            $row->fill($after);
            $row->save();

            if ($before === null) {
                History::record(Action::DEBT_TERMS_SAVED, 'account', $account->id, null, $after, ['account_id' => $account->id]);

                return;
            }

            $changed = array_keys(array_filter($after, static fn ($v, $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                History::record(Action::DEBT_TERMS_SAVED, 'account', $account->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), ['account_id' => $account->id]);
            }
        });
    }

    /**
     * A plan worked out from the form (or the address): starts_on, extra,
     * debts (account ids, with shown=1 once the form has been sent), order,
     * own (account ids in your own order) and move ("up-ID" or "down-ID",
     * which moves a debt in your own order and chooses it).
     *
     * @param  array<string, mixed>  $in
     */
    public function draft(array $in, string $today): Draft
    {
        $errors = [];
        $candidates = $this->owedToday($today);
        $withTerms = array_values(array_filter($candidates, static fn (array $c): bool => $c['terms'] !== null));
        $ids = array_map(static fn (array $c): int => $c['account']->id, $withTerms);
        $byId = [];

        foreach ($withTerms as $c) {
            $byId[$c['account']->id] = $c;
        }

        $startsOn = trim((string) ($in['starts_on'] ?? ''));

        if ($startsOn === '') {
            $startsOn = $today;
        } else {
            try {
                $startsOn = DateOnly::parse($startsOn)->format('Y-m-d');

                if ($startsOn > $today) {
                    $errors['starts_on'] = 'A plan starts today or on a day before it: it starts from the balances at the end of that day.';
                }
            } catch (InvalidArgumentException) {
                $errors['starts_on'] = 'Choose the day the plan starts.';
                $startsOn = $today;
            }
        }

        $extraTyped = trim((string) ($in['extra'] ?? ''));
        $extra = Money::zero();

        if ($extraTyped !== '') {
            try {
                $extra = AmountParser::parse($extraTyped);

                if ($extra->isNegative()) {
                    $errors['extra'] = 'The extra amount is $0.00 or more.';
                    $extra = Money::zero();
                }
            } catch (AmountException $e) {
                $errors['extra'] = $e->getMessage();
            }
        }

        $order = Order::tryFrom((string) ($in['order'] ?? '')) ?? Order::Snowball;
        $shown = ! empty($in['shown']);
        $ticked = array_map('intval', array_filter((array) ($in['debts'] ?? []), 'is_scalar'));
        $chosen = $shown ? array_values(array_filter($ids, static fn (int $id): bool => in_array($id, $ticked, true))) : $ids;

        if ($shown && $chosen === [] && $ids !== []) {
            $errors['debts'] = 'Choose at least one debt.';
        }

        // Your own order: as given, then any debt not in it, in the list's order.
        $given = array_map('intval', array_filter((array) ($in['own'] ?? []), 'is_scalar'));
        $own = array_values(array_unique(array_filter($given, static fn (int $id): bool => in_array($id, $chosen, true))));

        foreach ($chosen as $id) {
            if (! in_array($id, $own, true)) {
                $own[] = $id;
            }
        }

        if (preg_match('/^(up|down)-(\d+)$/', (string) ($in['move'] ?? ''), $m) === 1 && ($at = array_search((int) $m[2], $own, true)) !== false) {
            $to = $m[1] === 'up' ? $at - 1 : $at + 1;

            if (isset($own[$to])) {
                [$own[$at], $own[$to]] = [$own[$to], $own[$at]];
            }

            $order = Order::Custom;
        }

        $debts = [];
        $left = [];

        if (! isset($errors['starts_on'])) {
            foreach ($chosen as $id) {
                $account = $byId[$id]['account'];
                $balance = $this->balances->on($account, $startsOn);

                if ($balance === null) {
                    $left[] = ['account' => $account, 'why' => 'it opened on '.Show::day($account->opening_date).', after the start date'];
                } elseif (! $balance->isNegative()) {
                    $left[] = ['account' => $account, 'why' => 'nothing was owed on it at the end of '.Show::day($startsOn)];
                } else {
                    $debts[$id] = new Debt($id, $account->name, $balance->negated(), $byId[$id]['terms']);
                }
            }
        }

        $schedules = null;

        if ($errors === [] && $debts !== []) {
            $list = array_values($debts);
            $custom = array_values(array_filter(array_map(static fn (int $id): ?Debt => $debts[$id] ?? null, $own)));
            $schedules = [
                Order::Snowball->value => Schedule::of($list, Order::Snowball, $extra, $startsOn),
                Order::Avalanche->value => Schedule::of($list, Order::Avalanche, $extra, $startsOn),
                Order::Custom->value => Schedule::of($custom, Order::Custom, $extra, $startsOn),
                'minimums' => Schedule::minimumsOnly($list, $startsOn),
            ];
        }

        return new Draft($startsOn, $today, $extra, $extraTyped === '' ? '' : $extra->toPlainString(), $order, $candidates, $chosen, $own, $debts, $left, $errors, $schedules);
    }

    public function active(): ?DebtPlan
    {
        return DebtPlan::query()->where('status', DebtPlan::ACTIVE)->latest('id')->first();
    }

    /**
     * Keep a draft as the plan to track. The active plan, if there is one,
     * is archived: kept, read-only, and listed.
     *
     * The draft is worked out again once it is this save's turn, so the plan
     * starts from what is owed then, after any save it waited for.
     */
    public function keep(Draft $draft): DebtPlan
    {
        return Saving::run(function () use ($draft): DebtPlan {
            $draft = $this->draft($draft->query(), $draft->today);
            $schedule = $draft->chosen();

            if (! $draft->canKeep() || $schedule === null) {
                throw new KeepException($draft->errors === [] ? 'There is no debt in this plan to keep.' : 'This plan has something to fix first.');
            }

            foreach (DebtPlan::query()->where('status', DebtPlan::ACTIVE)->get() as $old) {
                $old->status = DebtPlan::ARCHIVED;
                $old->save();
                History::record(Action::DEBT_PLAN_ARCHIVED, 'debt_plan', $old->id, ['status' => DebtPlan::ACTIVE], ['status' => DebtPlan::ARCHIVED]);
            }

            $plan = DebtPlan::query()->create([
                'name' => self::orderLabel($draft->order).' from '.Show::day($draft->startsOn),
                'strategy' => $draft->order->value,
                'extra_minor' => $draft->extra->minor(),
                'budget_minor' => $schedule->budget->minor(),
                'starts_on' => $draft->startsOn,
                'status' => DebtPlan::ACTIVE,
            ]);

            foreach ($schedule->debts as $position => $debt) {
                DebtPlanDebt::query()->create([
                    'debt_plan_id' => $plan->id,
                    'account_id' => (int) $debt->key,
                    'position' => $position + 1,
                    'start_balance_minor' => $debt->owed->minor(),
                    ...$debt->terms->columns(),
                ]);
            }

            History::record(Action::DEBT_PLAN_STARTED, 'debt_plan', $plan->id, null, [
                'name' => $plan->name,
                'strategy' => $plan->strategy,
                'starts_on' => $draft->startsOn,
                'extra' => $draft->extra->toPlainString(),
                'budget' => $schedule->budget->toPlainString(),
                'debts' => array_map(static fn (Debt $d): array => ['account_id' => (int) $d->key, 'owed' => $d->owed->toPlainString()], $schedule->debts),
            ]);

            return $plan;
        });
    }

    /** @return list<Debt> a kept plan's debts as it started, in its order */
    public function debtsOf(DebtPlan $plan): array
    {
        return $plan->debts()->with('account')->get()
            ->map(static fn (DebtPlanDebt $d): Debt => new Debt($d->account_id, $d->account->name, $d->startBalance(), $d->terms()))
            ->all();
    }

    /** A kept plan's schedule, from its own snapshot in its own order. */
    public function scheduleOf(DebtPlan $plan): Schedule
    {
        return Schedule::of($this->debtsOf($plan), Order::Custom, $plan->extra(), $plan->starts_on->format('Y-m-d'));
    }

    /** Minimums only, from the same snapshot, as the plan's baseline. */
    public function minimumsOf(DebtPlan $plan): Schedule
    {
        return Schedule::minimumsOnly($this->debtsOf($plan), $plan->starts_on->format('Y-m-d'));
    }
}

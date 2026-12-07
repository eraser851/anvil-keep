<?php

namespace App\Plan\Debt;

use App\Models\Account;
use App\Money\Money;

/**
 * A plan being worked out on Plan › Debt, before it is kept (Keep 0.4, plan
 * section D): the start date, the extra amount, the debts in it, the order
 * chosen and your own order, and from them the three orders' schedules side
 * by side with minimums only as a baseline. Nothing in it is stored; keeping
 * it is App\Plan\Debt\Planner::keep().
 */
final readonly class Draft
{
    /**
     * @param  list<array{account: Account, owed: Money, terms: Terms|null}>  $candidates  the debts owed today, in the form's order
     * @param  list<int>  $chosen  the account ids ticked
     * @param  list<int>  $own  your own order: the ticked account ids, first to last
     * @param  array<int, Debt>  $debts  the debts in the plan, by account id, as owed at the end of the start date
     * @param  list<array{account: Account, why: string}>  $left  ticked debts left out, and why
     * @param  array<string, string>  $errors  field => what to fix
     * @param  array<string, Schedule>|null  $schedules  snowball, avalanche, custom and minimums; null when there is nothing to work out
     */
    public function __construct(
        public string $startsOn,
        public string $today,
        public Money $extra,
        public string $extraTyped,
        public Order $order,
        public array $candidates,
        public array $chosen,
        public array $own,
        public array $debts,
        public array $left,
        public array $errors,
        public ?array $schedules,
    ) {}

    /** The schedule in the order chosen. */
    public function chosen(): ?Schedule
    {
        return $this->schedules[$this->order->value] ?? null;
    }

    public function canKeep(): bool
    {
        return $this->errors === [] && $this->schedules !== null;
    }

    /** The draft as the address's query, so a link or a button can carry it. */
    public function query(): array
    {
        return [
            'shown' => 1,
            'starts_on' => $this->startsOn,
            'extra' => $this->extraTyped,
            'debts' => $this->chosen,
            'order' => $this->order->value,
            'own' => $this->own,
        ];
    }

    /** @return array<int, Account> the candidates' accounts by id */
    public function accounts(): array
    {
        $out = [];

        foreach ($this->candidates as $c) {
            $out[$c['account']->id] = $c['account'];
        }

        foreach ($this->left as $l) {
            $out[$l['account']->id] = $l['account'];
        }

        return $out;
    }
}

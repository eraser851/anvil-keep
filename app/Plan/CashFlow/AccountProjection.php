<?php

namespace App\Plan\CashFlow;

use App\Models\Account;
use App\Models\RecurringItem;
use App\Money\Money;

/**
 * One included account's projection (Keep 0.4, plan section C): from the
 * balance at the end of today, each day's events and everyday spending, and
 * the balance at the end of each day; its low point (the first lowest day)
 * and its low-balance warning (the first day below its cushion, when the
 * warning is on for it).
 */
final class AccountProjection
{
    /**
     * @param  list<array{day: int, date: string, events: list<Event>, everyday: Money, end: Money}>  $days
     * @param  array{date: string, balance: Money}  $low
     * @param  array{date: string, balance: Money, cushion: Money, cause: string|null, below: Money}|null  $warning  cause: the largest money-out event that day, or null for everyday spending
     * @param  list<array{item: RecurringItem, since: string}>  $overdueListed  overdue by more than 45 days: listed, not counted
     */
    public function __construct(
        public readonly Account $account,
        public readonly Money $start,
        public readonly Money $cushion,
        public readonly bool $warns,
        public readonly ?Everyday $everyday,
        public readonly array $days,
        public readonly array $low,
        public readonly ?array $warning,
        public readonly array $overdueListed,
        public readonly Money $eventsTotal,
    ) {}

    /** The balance at the end of the last day. */
    public function end(): Money
    {
        return $this->days === [] ? $this->start : $this->days[count($this->days) - 1]['end'];
    }

    /** The days to list: each with an event, the lowest day and the warning's day. */
    public function eventDays(): array
    {
        return array_values(array_filter($this->days, fn (array $d): bool => $d['events'] !== [] || $d['date'] === $this->low['date'] || $d['date'] === ($this->warning['date'] ?? null)));
    }

    /** @return list<Event> the overdue events assumed tomorrow */
    public function overdue(): array
    {
        $out = [];

        foreach ($this->days as $day) {
            foreach ($day['events'] as $event) {
                if ($event->kind === Event::OVERDUE) {
                    $out[] = $event;
                }
            }
        }

        return $out;
    }
}

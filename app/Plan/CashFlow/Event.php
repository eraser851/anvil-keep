<?php

namespace App\Plan\CashFlow;

use App\Models\PlannedItem;
use App\Models\RecurringItem;
use App\Money\Money;
use App\Support\DateOnly;
use App\Support\Show;

/**
 * Something cash flow expects on a day (Keep 0.4, plan section C): a
 * recurring item's occurrence, an overdue one assumed tomorrow, or a
 * one-time expected item.
 */
final class Event
{
    public const BILL = 'bill';

    public const SUBSCRIPTION = 'subscription';

    public const INCOME = 'income';

    public const TRANSFER = 'transfer';

    public const OVERDUE = 'overdue';

    public const ONE_TIME = 'one-time';

    public function __construct(
        public readonly string $date,
        public readonly string $name,
        public readonly Money $amount,
        public readonly string $kind,
        /** For an overdue one: the expected date it was not seen on. */
        public readonly ?string $since = null,
        public readonly bool $about = false,
        public readonly ?RecurringItem $item = null,
        public readonly ?PlannedItem $planned = null,
    ) {}

    /** "Overdue since Oct 20, assumed tomorrow", "About", "One-time". */
    public function note(): ?string
    {
        return match (true) {
            // Due today and not seen by the end of it: assumed tomorrow too, but not called overdue.
            $this->kind === self::OVERDUE && $this->since !== null && DateOnly::parse($this->since)->addDay()->format('Y-m-d') === $this->date => 'Due today, not seen yet, assumed tomorrow',
            $this->kind === self::OVERDUE && $this->since !== null => 'Overdue since '.Show::monthDay($this->since).', assumed tomorrow',
            $this->kind === self::ONE_TIME => 'One-time',
            $this->about => 'About',
            default => null,
        };
    }
}

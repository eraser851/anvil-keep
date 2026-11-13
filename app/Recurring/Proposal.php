<?php

namespace App\Recurring;

use App\Models\Category;
use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What detection proposes (plan decision V8): "Netflix.com, monthly, $15.49,
 * next around November 5". You confirm it or dismiss it.
 */
final class Proposal
{
    /**
     * @param  string  $kind  bill, subscription or income
     * @param  array{from: Money, to: Money, date: CarbonImmutable}|null  $priceChange  the last change between neighbouring amounts, when the last three are equal
     * @param  list<int>  $transactionIds  the run's transactions, oldest first
     * @param  int|null  $anchorDay  for the monthly rhythms: the day of the month it falls on (Keep 0.3)
     */
    public function __construct(
        public readonly string $payee,
        public readonly string $direction,
        public readonly string $kind,
        public readonly ?Category $category,
        public readonly int $accountId,
        public readonly Rhythm $rhythm,
        public readonly int $seen,
        public readonly CarbonImmutable $first,
        public readonly CarbonImmutable $last,
        public readonly Money $amount,
        public readonly bool $about,
        public readonly CarbonImmutable $next,
        public readonly bool $notSeenYet,
        public readonly ?array $priceChange,
        public readonly ?string $monthDays,
        public readonly array $transactionIds,
        public readonly ?int $anchorDay = null,
    ) {}

    /** "Interest Paid|in": what a dismissal and a confirmed item are matched by. */
    public function key(): string
    {
        return $this->payee.'|'.$this->direction;
    }

    /** Whether the last price change made it cost more (or, for income, pay more). */
    public function isRise(): bool
    {
        return $this->priceChange !== null && $this->priceChange['to']->abs()->compareTo($this->priceChange['from']->abs()) > 0;
    }
}

<?php

namespace App\Reports;

use App\Support\Month;
use App\Support\MonthRange;

/**
 * The months a report shows (Keep 0.3, plan decision W8): any stretch from the
 * month of the first transaction to this month. By default the last twelve
 * months, or fewer when the history is shorter. A month typed into the address
 * outside that stretch, or not a month at all, gives the default; a From after
 * the To is swapped. A month that isn't over yet is the one "partial" month.
 */
final class ReportRange
{
    /** How many months a report shows when none are chosen. */
    public const DEFAULT_MONTHS = 12;

    /**
     * @param  list<string>  $choices  every month that can be chosen, oldest first
     */
    private function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly array $choices,
        public readonly string $current,
    ) {}

    public static function from(mixed $from, mixed $to, string $current): self
    {
        $first = MonthRange::bounds()[0];
        $choices = Month::range($first, $current);
        $ok = static fn (mixed $m): bool => is_string($m) && Month::isValid($m) && $m >= $first && $m <= $current;
        $defaultFrom = max($first, Month::add($current, -(self::DEFAULT_MONTHS - 1)));

        $start = $ok($from) ? $from : $defaultFrom;
        $end = $ok($to) ? $to : $current;

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return new self($start, $end, $choices, $current);
    }

    /** @return list<string> */
    public function months(): array
    {
        return Month::range($this->from, $this->to);
    }

    /** The month in the range that isn't over yet, if any. */
    public function partial(): ?string
    {
        return $this->to === $this->current ? $this->current : null;
    }

    /** "November 2025 to October 2026", or "October 2026". */
    public function label(): string
    {
        return $this->from === $this->to ? Month::label($this->from) : Month::label($this->from).' to '.Month::label($this->to);
    }

    /** "Twelve months", "Three months", "One month". */
    public function count(): string
    {
        $n = count($this->months());
        $words = [1 => 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve'];

        return isset($words[$n]) ? $words[$n].' '.($n === 1 ? 'month' : 'months') : $n.' months';
    }

    /** @return array{from: string, to: string} */
    public function query(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}

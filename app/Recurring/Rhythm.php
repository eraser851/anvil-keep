<?php

namespace App\Recurring;

use App\Support\DateOnly;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * How often something repeats (Keep 0.2, plan decision V8; mockup questions
 * VM6 and VM7): every week, every two weeks, twice a month, monthly, every
 * three months or every year. Each has the tolerance detection allows, the
 * sightings it needs, and how many make a year (for a subscription's exact
 * annual cost, V9).
 */
enum Rhythm: string
{
    case Weekly = 'weekly';
    case EveryTwoWeeks = 'every-two-weeks';
    case TwiceAMonth = 'twice-a-month';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    /** "every week", "monthly", "every three months". */
    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'every week',
            self::EveryTwoWeeks => 'every two weeks',
            self::TwiceAMonth => 'twice a month',
            self::Monthly => 'monthly',
            self::Quarterly => 'every three months',
            self::Yearly => 'every year',
        };
    }

    /** "Every week", for a choice in a form. */
    public function choice(): string
    {
        return ucfirst($this->label());
    }

    /** How many times a year: 52, 26, 24, 12, 4 or 1. */
    public function perYear(): int
    {
        return match ($this) {
            self::Weekly => 52,
            self::EveryTwoWeeks => 26,
            self::TwiceAMonth => 24,
            self::Monthly => 12,
            self::Quarterly => 4,
            self::Yearly => 1,
        };
    }

    /** How many days off its schedule an occurrence may be. */
    public function tolerance(): int
    {
        return match ($this) {
            self::Weekly, self::EveryTwoWeeks => 1,
            self::TwiceAMonth, self::Monthly => 4,
            self::Quarterly => 7,
            self::Yearly => 10,
        };
    }

    /** How many sightings detection needs: three, or two for a yearly one. */
    public function least(): int
    {
        return $this === self::Yearly ? 2 : 3;
    }

    /** Days between occurrences, for the weekly rhythms. */
    public function days(): ?int
    {
        return match ($this) {
            self::Weekly => 7,
            self::EveryTwoWeeks => 14,
            default => null,
        };
    }

    /** Calendar months between occurrences, for the monthly rhythms. */
    public function months(): ?int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Quarterly => 3,
            self::Yearly => 12,
            default => null,
        };
    }

    /**
     * One step on (or back, with a minus count) from a date: days for the
     * weekly rhythms, calendar months for the others. A month step lands on
     * the anchor day (Keep 0.3): the item's own day of the month, or the
     * month's last day when the month is shorter, so a bill on the 31st is on
     * February 28 and then March 31 again. Without an anchor the date's own
     * day is kept. Twice a month has no single step; see monthOn().
     */
    public function step(DateTimeInterface|string $date, int $count = 1, ?int $anchor = null): CarbonImmutable
    {
        $day = DateOnly::parse($date);

        return match ($this) {
            self::Weekly, self::EveryTwoWeeks => $day->addDays($count * (int) $this->days()),
            self::TwiceAMonth => self::monthOn($day, $count),
            default => self::onDay($day->startOfMonth()->addMonthsNoOverflow($count * (int) $this->months()), $anchor ?? (int) $day->format('j')),
        };
    }

    /** A day of a month: the anchor day, or the month's last day when the month is shorter. */
    public static function onDay(CarbonImmutable $month, int $anchor): CarbonImmutable
    {
        return $month->startOfMonth()->setDay(min(max(1, $anchor), (int) $month->daysInMonth));
    }

    /**
     * One calendar month on from a date, for twice a month: a month's last
     * day steps to the next month's last day.
     */
    public static function monthOn(DateTimeInterface|string $date, int $count = 1): CarbonImmutable
    {
        $day = DateOnly::parse($date);

        if ($day->isLastOfMonth()) {
            return $day->startOfMonth()->addMonthsNoOverflow($count)->endOfMonth()->startOfDay();
        }

        return $day->addMonthsNoOverflow($count);
    }

    /** @return list<self> in the order detection tries them */
    public static function detected(): array
    {
        return [self::Weekly, self::EveryTwoWeeks, self::TwiceAMonth, self::Monthly, self::Quarterly, self::Yearly];
    }
}

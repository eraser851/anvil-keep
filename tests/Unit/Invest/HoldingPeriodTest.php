<?php

namespace Tests\Unit\Invest;

use App\Invest\HoldingPeriod;
use App\Invest\Term;
use InvalidArgumentException;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Short or long term (Keep 0.5, plan decision Y8): long when sold later than
 * the one-year anniversary; the anniversary of a month's last day is that
 * month's last day a year later (pending the preparer's confirmation).
 */
class HoldingPeriodTest extends TestCase
{
    public function test_month_ends_and_leap_days(): void
    {
        // February 28, 2023 runs to February 29, 2024, so long term starts March 1, 2024.
        $this->assertSame('2024-02-29', HoldingPeriod::anniversary('2023-02-28'));
        $this->assertSame(Term::Short, HoldingPeriod::term('2023-02-28', '2024-02-29'));
        $this->assertSame(Term::Long, HoldingPeriod::term('2023-02-28', '2024-03-01'));
        // February 29, 2024 runs to February 28, 2025.
        $this->assertSame('2025-02-28', HoldingPeriod::anniversary('2024-02-29'));
        $this->assertSame(Term::Short, HoldingPeriod::term('2024-02-29', '2025-02-28'));
        $this->assertSame(Term::Long, HoldingPeriod::term('2024-02-29', '2025-03-01'));
        // A month's last day that is not February: April 30 runs to April 30.
        $this->assertSame(Term::Short, HoldingPeriod::term('2025-04-30', '2026-04-30'));
        $this->assertSame(Term::Long, HoldingPeriod::term('2025-04-30', '2026-05-01'));
        // An ordinary day: the same day a year later is still short.
        $this->assertSame(Term::Short, HoldingPeriod::term('2025-03-10', '2026-03-10'));
        $this->assertSame(Term::Long, HoldingPeriod::term('2025-03-10', '2026-03-11'));
        // Publication 550's example: bought January 31, 2024; January 29, 2025 short, February 6, 2025 long.
        $this->assertSame(Term::Short, HoldingPeriod::term('2024-01-31', '2025-01-29'));
        $this->assertSame(Term::Long, HoldingPeriod::term('2024-01-31', '2025-02-06'));
        // A sale the same day it was bought.
        $this->assertSame(Term::Short, HoldingPeriod::term('2026-05-12', '2026-05-12'));
    }

    public function test_every_case_the_fixture_worked_by_hand(): void
    {
        $cases = InvestFixture::expected()['term_cases'];

        foreach ($cases as $c) {
            $this->assertSame($c['anniversary'], HoldingPeriod::anniversary($c['acquired']), $c['acquired']);
            $this->assertSame($c['term'], HoldingPeriod::term($c['acquired'], $c['sold'])->value, $c['acquired'].' '.$c['sold']);
        }

        $this->assertCount(12, $cases);
    }

    public function test_a_day_that_is_not_in_the_calendar_is_refused(): void
    {
        foreach (['2025-02-29', '2025-13-01', '2025-1-5', 'yesterday'] as $day) {
            try {
                HoldingPeriod::term($day, '2026-01-01');
                $this->fail("{$day} was taken as a day.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

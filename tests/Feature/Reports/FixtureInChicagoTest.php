<?php

namespace Tests\Feature\Reports;

use Anvil\Platform\SettingsStore;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * The Moreno household's year, opened at 11 p.m. on October 24, 2026 in Chicago
 * (already 4 a.m. on October 25 in UTC), on an install whose time zone is
 * America/Chicago. The time zone changes only which day is today: every figure
 * is the one the fixture works out by hand for October 24, the same as on UTC
 * at noon (HouseholdReportsTest, HomeScreenTest). Stored data is not touched.
 */
class FixtureInChicagoTest extends TestCase
{
    use BuildsTheYear;
    use RunsOnEngines;

    public function test_late_in_the_evening_in_chicago_the_figures_are_october_24s(): void
    {
        $this->buildTheYear();
        $this->addTheYearsPlans();

        app(SettingsStore::class)->updateTimezone('America/Chicago');
        $this->at('2026-10-25 04:00');

        $range = ['from' => '2025-11', 'to' => '2026-10'];

        $this->get(route('reports.in-out', $range))->assertOk()
            ->assertSee('$80,815.23')->assertSee('$68,632.26')->assertSee('+$12,182.97')
            ->assertSee('* October to the 24th.');
        $this->get(route('reports.spending', $range))->assertOk()->assertSee('$68,632.26')->assertSee('$13,777.79');
        $this->get(route('reports.net-worth', $range))->assertOk()
            ->assertSeeInOrder(['Nov 30, 2025', "\u{2212}\$490.75", 'Oct 24, 2026', '$11,953.20'])
            ->assertDontSee('Oct 25, 2026');

        $this->get(route('home'))->assertOk()
            ->assertSee('Today, Oct 24')
            ->assertSeeInOrder(['Net worth', '$11,953.20', 'You own $28,428.36 and owe $16,475.16']);

        $this->get(route('budget'))->assertOk()->assertSee('<strong>October 2026</strong>', false);
    }
}

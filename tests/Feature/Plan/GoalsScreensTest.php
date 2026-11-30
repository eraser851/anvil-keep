<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Models\Category;
use App\Models\Goal;
use App\Plan\Gauge\Gauge;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 7: Plan › Goals and the emergency-fund gauge on screen
 * (mockups XM3 to XM14), with the fixture's figures: the list with each
 * goal's figures, one goal with its chart's sentence, table and entries, the
 * date passed, over-earmarked (as on July 31), reached (as on November 4,
 * "Mark as reached" offered and never set by itself), the add form, the
 * gauge with its six months, the essential categories, and the empty state.
 * No advice wording anywhere.
 */
class GoalsScreensTest extends TestCase
{
    use BuildsThePlan;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    /** Words that would be advice, which Plan never uses (X17). */
    private const ADVICE = ['recommend', 'you should', 'we suggest', 'advice', 'try to', 'aim for', 'experts'];

    public function test_goals_the_gauge_and_a_goal_show_the_fixtures_figures(): void
    {
        $this->buildThePlan();

        $list = $this->get(route('plan'))->assertOk()
            ->assertSee('<nav class="subnav" aria-label="Plan">', false)
            ->assertSeeInOrder(['1.7 months', 'of essential spending', 'Below your target of 4 months ($18,371.76).', 'Emergency money $8,005.12 ÷ $4,592.94 a month, rounded down.'])
            ->assertSee('Essential spending averaged over the last 6 complete months (April 2026 to September 2026): $4,592.94 a month.')
            ->assertSeeInOrder(['San Diego trip', '$1,200.00', 'of', '$1,500.00', '80%', '$300.00 a month to reach it by Nov 14, 2026 (1 month)', 'Earmarked in Joint Savings', 'Last 3 months: +$133.33 a month. At this pace, about 3 months.'])
            ->assertSeeInOrder(['Next car', '$7,000.00', '$9,000.00', '77%', 'The date has passed. $2,000.00 is still to save.', 'Last 3 months: +$166.67 a month. At this pace, about 12 months.'])
            ->assertSeeInOrder(['New laptop', '$512.44', '$1,800.00', '28%', '$257.52 a month to reach it by Mar 31, 2027 (5 months)', 'Recorded by hand: Keep can&#039;t check it against a balance', 'Last 3 months: +$100.00 a month. At this pace, about 13 months.'], false)
            ->assertSee('Joint Savings holds $12,650.00; $8,200.00 of it is earmarked (San Diego trip and Next car) and $4,450.00 is not.')
            ->assertDontSee('less than its earmarks');
        $this->assertNoAdvice($list->getContent());

        $trip = Goal::query()->where('name', 'San Diego trip')->sole();
        $page = $this->get(route('goals.show', $trip))->assertOk()
            ->assertSee('San Diego trip: $1,200.00 saved on Oct 24, 2026, from $400.00 at the end of June 2026.')
            ->assertSeeInOrder(['Saved', '$1,200.00', '80% of $1,500.00', 'Left', '$300.00', 'By Nov 14, 2026', 'A month needed', '$300.00', '1 month, rounded up to the cent', 'Last 3 months', '+$133.33'])
            ->assertSee('The last 3 months = the change from Jun 30, 2026 ($400.00) to Sep 30, 2026 ($800.00) ÷ 3, half up.')
            ->assertSeeInOrder(['Jun 30, 2026', '$400.00', '26%', 'Jul 31, 2026', '$400.00', '26%', 'Aug 31, 2026', '$800.00', '53%', 'Sep 30, 2026', '$800.00', '53%', 'Oct 24, 2026 (today)', '$1,200.00', '80%'])
            ->assertSeeInOrder(['Jun 4, 2026', 'June', 'Transfer from Everyday Checking, Jun 4', '+$400.00']);
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(2, $doc->query('//figure[@class="chart"]//svg[@role="img"]/title[starts-with(., "San Diego trip: $1,200.00 saved")]')->length, 'the chart says the finding in its title, wide and narrow');
        $this->assertSame(1, $doc->query('//figure[@class="chart"]//a[@href="#goal-table"]')->length, 'the table is one link away');
        $this->assertNoAdvice($page->getContent());

        $car = Goal::query()->where('name', 'Next car')->sole();
        $this->get(route('goals.show', $car))->assertOk()
            ->assertSee('The date has passed.')->assertSee('$2,000.00 is still to save. The target date was September 30, 2026.')
            ->assertSeeInOrder(['Still to save', '$2,000.00', 'The date has passed']);

        $this->get(route('goals.show', Goal::query()->where('name', 'New laptop')->sole()))->assertOk()->assertSee('Recorded by hand: Keep can&#039;t check it against a balance', false);

        // The gauge and its six months.
        $gauge = $this->get(route('gauge'))->assertOk()
            ->assertSeeInOrder(['Emergency money: the whole of Emergency Fund', '1.7 months', 'Below your target of 4 months ($18,371.76).'])
            ->assertSeeInOrder(['Emergency money', '$8,005.12', 'Essential spending', '$4,592.94', 'To the target', '$10,366.64', '4 × $4,592.94 = $18,371.76'])
            ->assertSeeInOrder(['The six months behind the figure', 'Apr 2026', 'Sep 2026', 'Rent or mortgage', '$1,850.00', 'Utilities', '$161.61', 'Car loan payment (transfer)', '$389.47', 'Essential', '$4,699.85', '$4,991.37', '$5,159.78', '$4,418.60', '$4,547.49', '$3,740.57'])
            ->assertSee('Six months $27,557.66 ÷ 6 = $4,592.94 a month, half up. Months covered = $8,005.12 ÷ $4,592.94, rounded down to one decimal: 1.7.')
            ->assertSee('Yours to set; there is no default.');
        $this->assertNoAdvice($gauge->getContent());

        // A typed figure, labelled wherever it shows.
        $this->post(route('gauge.save'), ['source' => 'typed', 'typed' => '3,000.00', 'target' => 'other', 'months' => '4'])->assertRedirect(route('gauge'));
        $this->get(route('gauge'))->assertOk()->assertSee('2.6 months')->assertSee('typed by you')->assertSee('Below your target of 4 months ($12,000.00).')
            ->assertSee('From your history it would be $4,592.94.');
        $this->get(route('plan'))->assertSee('2.6 months')->assertSee('typed by you');
        $this->post(route('gauge.save'), ['source' => 'history', 'target' => 'none'])->assertRedirect(route('gauge'));
        $this->get(route('gauge'))->assertSee('No target set: the gauge shows months covered only.');
        $this->assertNull(Goal::query()->where('is_emergency', true)->value('target_months'));

        // The essential categories as they are now.
        $essential = $this->get(route('gauge.essential'))->assertOk()->assertSee('Your essential categories');
        $this->assertSame(13, $this->xpath($this->htmlDocument($essential->getContent()))->query('//input[@name="essential[]"][@checked]')->length);

        // Over-earmarked, as the page looked on July 31.
        $this->at('2026-07-31 12:00');
        $this->get(route('goals.show', $car))->assertOk()
            ->assertSee('Joint Savings holds $250.00 less than its earmarks.')
            ->assertSee('It holds $7,650.00; its earmarks add up to $7,900.00: San Diego trip $400.00 and Next car $7,500.00. Keep doesn\'t move or cut any earmark.', false)
            ->assertSeeInOrder(['Jul 31, 2026 (today)', '$7,500.00', '83%', 'Held $250.00 less than its earmarks']);
        $this->get(route('plan'))->assertSee('Joint Savings holds $250.00 less than its earmarks.');

        // Reached, on November 4 with the thirteenth month's entry: offered, never set.
        $this->at('2026-11-04 12:00');
        $this->post(route('goals.entries.store', $trip), ['date' => '2026-11-04', 'amount' => '300.00', 'direction' => 'in', 'memo' => 'The rest'])->assertRedirect(route('goals.show', $trip));
        $this->get(route('goals.show', $trip))->assertOk()
            ->assertSee('$1,500.00 of $1,500.00: the target is reached.')
            ->assertSee('Keep never marks it for you.')
            ->assertSee('Mark as reached');
        $this->assertSame(Goal::ACTIVE, $trip->refresh()->status);
        $this->post(route('goals.status', $trip), ['status' => 'reached'])->assertRedirect(route('goals.show', $trip));
        $this->assertSame(Goal::REACHED, $trip->refresh()->status);
    }

    public function test_the_empty_state_the_form_and_the_first_use_of_the_gauge(): void
    {
        $this->at('2026-10-24 12:00');
        $savings = $this->account('Rainy day', AccountKind::Savings, '2000.00', '2026-01-01');
        $checking = $this->account('Checking', AccountKind::Checking, '500.00', '2026-01-01');
        $this->typed($checking, '2026-02-03', '-120.00', 'Safeway', $this->starter('Food › Groceries'));

        $this->get(route('plan'))->assertOk()->assertSee('Save toward something')->assertSee('Add a goal')
            ->assertSee('The emergency-fund gauge shows here once one goal is marked as the emergency fund.');
        $this->get(route('plan.debt'))->assertOk()->assertSee("The debt planner isn't built yet", false);

        $form = $this->get(route('goals.create'))->assertOk()->assertSee('Where its money is')
            ->assertSee('Set aside inside an account')->assertSee('A whole account')->assertSee("No account: I'll record it by hand", false)
            ->assertSee('This is the emergency fund');
        $this->assertNoAdvice($form->getContent());

        $this->post(route('goals.store'), ['name' => '', 'money' => 'earmark'])->assertSessionHasErrors('name');
        $this->post(route('goals.store'), ['name' => 'Kitchen table', 'money' => 'earmark', 'account' => $savings->id, 'target' => ''])->assertSessionHasErrors('target');
        $this->post(route('goals.store'), ['name' => 'Rainy day', 'money' => 'whole', 'account' => $savings->id, 'emergency' => '1', 'target_months' => '3'])->assertRedirect();
        $fund = Goal::query()->sole();
        $this->assertSame([true, 3, null], [$fund->is_emergency, $fund->target_months, $fund->target_minor]);

        // First use of the gauge: the suggested set is offered, nothing marked until saved.
        $this->get(route('plan'))->assertOk()->assertSee('Mark your essential categories');
        $first = $this->get(route('gauge.essential'))->assertOk()->assertSee('A suggested set is ticked. Nothing is marked until you save,');
        $this->assertSame(13, $this->xpath($this->htmlDocument($first->getContent()))->query('//input[@name="essential[]"][@checked]')->length);
        $this->assertSame(0, Category::query()->where('essential', true)->count());

        $this->post(route('gauge.essential.store'), ['essential' => app(Gauge::class)->suggestedIds()])->assertRedirect(route('gauge'));
        $this->assertSame(13, Category::query()->where('essential', true)->count());
        // Eight complete months of history, so the last 6 count; the groceries were in February: no number.
        $this->get(route('gauge'))->assertOk()->assertSee('No essential spending in the last 6 months.')->assertDontSee('Keep needs 3 complete months');
    }

    private function assertNoAdvice(string $html): void
    {
        $text = mb_strtolower(strip_tags($html));

        foreach (self::ADVICE as $words) {
            $this->assertStringNotContainsString($words, $text, "\"{$words}\" would be advice");
        }
    }
}

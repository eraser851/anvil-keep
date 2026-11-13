<?php

namespace Tests\Feature\Screens;

use App\Budget\BudgetService;
use App\Models\BudgetAmount;
use App\Models\BudgetRollover;
use App\Models\HistoryEntry;
use App\Settings\HouseholdSettings;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Budget (Keep 0.2, plan decisions V1 to V3; mockups budget, budget-setup,
 * budget-category, budget-envelope and budget-empty), with the sample
 * household: every figure the mockups show, to the cent.
 */
class BudgetScreensTest extends TestCase
{
    use LoadsTheSample;
    use RunsOnEngines;

    public function test_octobers_budget_by_group_with_rollover_and_whats_over(): void
    {
        $this->loadTheSample();

        $this->get(route('budget'))->assertOk()
            ->assertSee('Set up November')
            ->assertSeeInOrder(['‹ September', 'October 2026', 'November ›'])
            ->assertSeeInOrder([
                'Budgeted', '$5,780.00', '24 categories',
                'Spent', '$5,075.98', 'In budgeted categories, to Oct 24',
                'Left', '$2,295.18', 'With $1,591.16 carried in',
                'Over', '1', 'Fun › Entertainment',
            ])
            // Keep 0.3 (WM22): each group folds to its line of Available, Spent and Left; what a category carried in is in its line.
            ->assertSeeInOrder([
                'Home', 'Available', '$2,377.59', 'Spent', '$2,060.45', 'Left', '$317.14',
                'Rent or mortgage', '$1,850.00 of $1,850.00', '$1,850.00', '$1,850.00', '$0.00',
                'Home improvement', 'Rolls over', '$210.45 of $527.59, $452.59 carried in', '$527.59', '$210.45', '$317.14',
            ])
            ->assertSeeInOrder(['Groceries', '$732.81 of $950.00', '$950.00', '$732.81', '$217.19'])
            ->assertSeeInOrder(['Car maintenance', 'Rolls over', "\$0.00 of \$22.15, \u{2212}\$127.85 carried in", '$22.15', '$0.00', '$22.15'])
            ->assertSeeInOrder(['Entertainment', '$86.25 of $60.00', '$60.00', '$86.25', 'Over by $26.25'])
            ->assertSeeInOrder(['Travel', 'Rolls over', '$730.60 of $856.75, $531.75 carried in', '$856.75', '$730.60', '$126.15'])
            ->assertSee('Total: $7,371.16 available, $5,075.98 spent, $2,295.18 left, with $1,591.16 carried in.')
            ->assertSee('<rect class="meter-fill" y="4" width="39.8" height="6"></rect>', false)
            ->assertSee('class="pace over"', false)
            ->assertSee('Nothing in October so far.')
            ->assertSeeInOrder(['Needs a category', '$76.25', 'in 4 transactions'])
            ->assertSeeInOrder([
                'Paycheck, expected', '$9,552.66', '(three this month)',
                'Paycheck, received', '$6,368.44', '(Oct 1 and Oct 15; one more on Oct 29)',
                'Interest', '$11.04', '(not expected)',
            ]);
    }

    public function test_a_month_before_the_first_budget_shows_what_was_spent(): void
    {
        $this->loadTheSample();

        $this->get(route('budget', ['month' => '2025-12']))->assertOk()
            ->assertSee('No budget yet')
            ->assertSee('Set up a budget')
            ->assertSee('class="illustration"', false)
            ->assertSee('Months before your first budget show what you spent only.')
            ->assertSee('What you spent');
    }

    public function test_march_lists_what_was_not_budgeted(): void
    {
        $this->loadTheSample();

        $this->get(route('budget', ['month' => '2026-03']))->assertOk()
            ->assertSeeInOrder(['Not budgeted', 'Spending with no amount', 'Home › Furniture', '$349.00']);
    }

    public function test_setting_up_november_from_octobers_amounts_or_the_average(): void
    {
        $this->loadTheSample();

        $this->get(route('budget.setup', ['month' => '2026-11']))->assertOk()
            ->assertSee('Set up November\'s budget')
            ->assertSee('October\'s amounts, as they are', false)
            ->assertSee('The average of what you spent in August, September and October')
            ->assertSeeInOrder(['Groceries', '$950.00'])
            ->assertSee('value="950.00"', false)
            ->assertSee('Two paychecks: Nov 12 and Nov 26.')
            ->assertSee('Save November\'s budget', false);

        $groceries = $this->sampleCategory('Food › Groceries');
        $average = app(BudgetService::class)->average('2026-11')[$groceries->id];
        $this->get(route('budget.setup', ['month' => '2026-11', 'start' => 'average']))->assertOk()
            ->assertSee('value="'.$average->toPlainString().'"', false);

        // Save November: groceries up, Dining out to nothing; Groceries rolls over now.
        $this->post(route('budget.setup.store'), [
            'month' => '2026-11',
            'amount' => [$groceries->id => '1000.00', $this->sampleCategory('Food › Dining out')->id => ''],
            'rollover' => [$groceries->id, $this->sampleCategory('Fun › Travel')->id],
            'mode' => 'classic',
        ])->assertRedirect(route('budget', ['month' => '2026-11']))->assertSessionHas('status', 'Saved November 2026\'s budget.');

        $november = app(BudgetService::class)->month('2026-11');
        $this->assertSame('$1,000.00', $november->line('Food › Groceries')->budgeted->format());
        $this->assertNull($november->line('Food › Dining out'));
        $this->assertTrue($november->line('Food › Groceries')->rollover);
        $this->assertFalse(BudgetRollover::query()->where('category_id', $this->sampleCategory('Home › Home improvement')->id)->exists());
        $this->assertSame(1, HistoryEntry::query()->where('action', 'budget.set')->where('new_values', 'like', '%2026-11%')->count());

        // October is as it was.
        $this->assertSame('$950.00', app(BudgetService::class)->month('2026-10')->line('Food › Groceries')->budgeted->format());
        $this->assertSame(2, BudgetAmount::query()->where('month', '2026-11')->count());
    }

    public function test_a_categorys_rollover_month_by_month(): void
    {
        $this->loadTheSample();
        $travel = $this->sampleCategory('Fun › Travel');

        $this->get(route('budget.category', [$travel, 'month' => '2026-10']))->assertOk()
            ->assertSeeInOrder(['Budgeted', '$325.00', 'Carried in', '$531.75', 'Left over from September', 'Spent', '$730.60', 'Left', '$126.15', 'Carries into November'])
            ->assertSeeInOrder(['January 2026', 'October 2026'])
            ->assertSee('Carry what is left, or overspent, into next month');

        $car = $this->sampleCategory('Transportation › Car maintenance');
        $this->get(route('budget.category', [$car, 'month' => '2026-10']))->assertSeeInOrder(['January 2026', '$150.00', '$684.50', 'Over by $534.50']);

        $this->post(route('budget.rollover', $travel), ['rollover' => '0', 'month' => '2026-10'])->assertRedirect();
        $this->assertSame('$0.00', app(BudgetService::class)->month('2026-10')->line('Fun › Travel')->carriedIn->format());
    }

    public function test_envelope_mode_to_assign_and_a_move_that_covers_overspending(): void
    {
        $this->loadTheSample();
        app(HouseholdSettings::class)->setBudgetMode('envelope');
        $ent = $this->sampleCategory('Fun › Entertainment');
        $over = app(BudgetService::class)->envelope('2026-10')->line('Fun › Entertainment')['available'];
        $this->assertTrue($over->isNegative());

        $this->get(route('budget'))->assertOk()
            ->assertSee('Envelope mode is on for the household.')
            ->assertSeeInOrder(['To assign', '$2,300.60'])
            ->assertSee('Fun › Entertainment is overspent by '.$over->abs()->formatUnsigned().'.')
            ->assertSee('Move '.$over->abs()->formatUnsigned())
            ->assertSee('Moves this year')
            ->assertSee('Moved $252.75 from Fun › Entertainment to Fun › Travel: <q>For San Diego</q>.', false);

        $dining = $this->sampleCategory('Food › Dining out');
        $moves = HistoryEntry::query()->where('action', 'budget.moved')->count();
        $this->post(route('budget.moves.store'), ['from' => (string) $dining->id, 'to' => (string) $ent->id, 'amount' => $over->abs()->toPlainString(), 'month' => '2026-10'])
            ->assertRedirect(route('budget', ['month' => '2026-10']));

        $this->assertTrue(app(BudgetService::class)->envelope('2026-10')->line('Fun › Entertainment')['available']->isZero());
        $this->get(route('budget'))->assertDontSee('is overspent by');
        $this->assertSame($moves + 1, HistoryEntry::query()->where('action', 'budget.moved')->count());
    }
}

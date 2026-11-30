<?php

namespace Tests\Feature;

use App\Support\Navigation;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Plan and Taxes leave the navigation until they are built (Keep 0.3, plan
 * decision W12): the sidebar is Home, Spending, Budget, then Settings apart,
 * and /taxes, from an old bookmark, answers with a plain "not built yet"
 * page instead of "Page not found". Taxes says what is planned (W13):
 * deduction tracking and a year-end summary for a preparer, later; no 1040
 * estimator and no printing onto tax forms. Keep 0.4 builds Plan: /plan is
 * Plan › Goals, out of the navigation until the plan's step 11.
 */
class NotBuiltYetTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    public function test_plan_and_taxes_are_not_in_the_navigation(): void
    {
        $this->assertSame(['Home', 'Spending', 'Budget'], array_column((new Navigation)->destinations(), 'label'));

        $links = $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()))->query('//nav[@aria-label="Main"]//a');
        $this->assertSame(['Home', 'Spending', 'Budget', 'Settings'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($links)));
    }

    public function test_their_addresses_answer_with_a_plain_not_built_yet_page(): void
    {
        // Keep 0.4 builds Plan (steps 7 and 8: Goals and Cash flow); it returns to the
        // navigation with the plan's step 11. Its address answers with Goals meanwhile.
        $this->get('/plan')->assertOk()->assertSee('<nav class="subnav" aria-label="Plan">', false)->assertDontSee('isn&#039;t built yet', false);

        foreach (['/taxes' => 'Taxes'] as $path => $name) {
            $response = $this->get($path)->assertOk();
            $response->assertSee('<h1>'.$name.' isn&#039;t built yet</h1>', false)
                ->assertDontSee('Page not found')
                ->assertSee('href="'.route('home').'"', false);
            $this->assertSame(0, $this->xpath($this->htmlDocument($response->getContent()))->query('//nav[@aria-label="Main"]//a[@aria-current="page"]')->length);
        }

        $this->get('/taxes')
            ->assertSee('deduction tracking and a year-end summary for your tax preparer')
            ->assertSee('It is not tax advice and does not e-file.')
            ->assertDontSee('1040')
            ->assertDontSee('print forms');
    }
}

<?php

namespace Tests\Feature;

use App\Support\Navigation;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Plan and Taxes left the navigation in Keep 0.3 until they were built
 * (decision W12), and /taxes answered with a plain "not built yet" page.
 * Keep 0.4 built Plan and put it back (X18): /plan is Plan › Goals. Keep 0.6
 * builds Taxes and puts it back after Plan: /taxes is Taxes › Year, with the
 * disclaimer on every Taxes page. There is no 1040 estimator and nothing is
 * printed onto tax forms (W13, kept by the 0.6 plan).
 */
class NotBuiltYetTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    public function test_plan_and_taxes_are_back_in_the_navigation(): void
    {
        $this->assertSame(['Home', 'Spending', 'Budget', 'Plan', 'Taxes'], array_column((new Navigation)->destinations(), 'label'));

        $links = $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()))->query('//aside//nav[@aria-label="Main"]//a');
        $this->assertSame(['Home', 'Spending', 'Budget', 'Plan', 'Taxes', 'Settings'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($links)));
    }

    public function test_their_addresses_answer_with_their_first_tab_and_nothing_says_not_built_yet(): void
    {
        $this->get('/plan')->assertOk()->assertSee('<nav class="subnav" aria-label="Plan">', false)->assertDontSee('built yet');

        $response = $this->get('/taxes')->assertOk()
            ->assertSee('<nav class="subnav" aria-label="Taxes">', false)
            ->assertDontSee('built yet')
            ->assertSee("Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything.", false)
            ->assertDontSee('1040');
        $x = $this->xpath($this->htmlDocument($response->getContent()));
        $this->assertSame(['Taxes'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($x->query('//aside//nav[@aria-label="Main"]//a[@aria-current="page"]'))));
        $this->assertSame(['Year'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($x->query('//nav[@aria-label="Taxes"]//a[@aria-current="page"]'))));
        $this->assertFileDoesNotExist(resource_path('views/pages/taxes.blade.php'));
    }
}

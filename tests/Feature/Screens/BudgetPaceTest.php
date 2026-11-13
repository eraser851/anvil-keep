<?php

namespace Tests\Feature\Screens;

use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * The month's budget in Keep 0.3 (the design critique; mockup budget, WM21
 * and WM22; plan G): a "today" mark across every bar of the current month
 * only; "near the limit" in amber at 90% or more spent and not over, said in
 * words too; groups as disclosures that work without JavaScript, open by
 * default, each folding to its line with Available, Spent and Left; and each
 * category as two lines on a phone (its name and what's left, then the bar
 * and "spent of available").
 */
class BudgetPaceTest extends TestCase
{
    use BuildsTheYear;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_budget_shows_pace_near_the_limit_and_groups_that_fold(): void
    {
        $this->buildTheYear();
        $this->addTheYearsPlans();

        $html = $this->get(route('budget', ['month' => '2026-10']))->assertOk()->getContent();
        $x = $this->xpath($this->htmlDocument($html));

        // Today, October 24: 24 of 31 days, the mark at 77.4% on every bar.
        $marks = $x->query('//svg[contains(@class, "pace")]//line[@class="today"]');
        $bars = $x->query('//svg[contains(@class, "pace")]');
        $this->assertSame(24, $bars->length);
        $this->assertSame(24, $marks->length);
        $this->assertSame('77.4', $marks->item(0)->getAttribute('x1'));
        $this->assertStringContainsString('Today, Oct 24 (77% of the month)', $html);

        // Groups: disclosures, open by default, each line with Available, Spent and Left.
        $groups = $x->query('//details[contains(@class, "budget-group")]');
        $this->assertGreaterThan(5, $groups->length);
        foreach ($groups as $group) {
            /** @var DOMElement $group */
            $this->assertTrue($group->hasAttribute('open'));
        }
        $home = $x->query('//details[contains(@class, "budget-group")][summary//*[@class="g-name"][.="Home"]]/summary')->item(0);
        $this->assertNotNull($home);
        $this->assertSame('Home Available $2,377.59 Spent $2,060.45 Left $317.14', preg_replace('/\s+/', ' ', trim($home->textContent)));

        // Insurance: $148.20 of $150.00 is near the limit (98.8%), in amber and in words; Entertainment is over.
        $insurance = $x->query('//tr[.//a[.="Insurance"]]')->item(0);
        $this->assertNotNull($insurance);
        $this->assertSame(1, $x->query('.//svg[contains(@class, "pace") and contains(@class, "near")]', $insurance)->length);
        $this->assertSame('$1.80 left', trim($x->query('.//*[@class="near-limit"]', $insurance)->item(0)->textContent));
        $this->assertStringContainsString('$148.20 of $150.00', $insurance->textContent);
        $entertainment = $x->query('//tr[.//a[.="Entertainment"]]')->item(0);
        $this->assertSame(1, $x->query('.//svg[contains(@class, "pace") and contains(@class, "over")]', $entertainment)->length);
        $this->assertStringContainsString('Over by $26.25', $entertainment->textContent);
        // Groceries, $732.81 of $950.00 (77%), is neither.
        $groceries = $x->query('//tr[.//a[.="Groceries"]]')->item(0);
        $this->assertSame('pace', $x->query('.//svg', $groceries)->item(0)->getAttribute('class'));
        // A rollover category's line says what was carried in.
        $this->assertStringContainsString('$210.45 of $527.59, $452.59 carried in', $x->query('//tr[.//a[.="Home improvement"]]')->item(0)->textContent);

        // Two lines on a phone: the category cell holds the name and the bar with "spent of available".
        $cell = $x->query('.//td[contains(@class, "c-cat")]', $groceries)->item(0);
        $this->assertSame(1, $x->query('.//*[@class="cat-name"]', $cell)->length);
        $this->assertSame(1, $x->query('.//*[@class="cat-bar"]', $cell)->length);

        // A month that is over has no "today" mark.
        $past = $this->xpath($this->htmlDocument($this->get(route('budget', ['month' => '2026-09']))->assertOk()->getContent()));
        $this->assertGreaterThan(0, $past->query('//svg[contains(@class, "pace")]')->length);
        $this->assertSame(0, $past->query('//line[@class="today"]')->length);
    }
}

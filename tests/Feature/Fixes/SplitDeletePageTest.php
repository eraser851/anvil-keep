<?php

namespace Tests\Feature\Fixes;

use App\Money\Money;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use DOMElement;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.4, step 11: the delete page of a split transaction said "Needs a
 * category" (a split transaction has no category of its own; its lines do).
 * It now says "Split" and lists each line's category and amount, a line
 * with no category as "Needs a category", as the transaction lists do.
 */
class SplitDeletePageTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_delete_page_of_a_split_transaction_shows_its_lines_not_needs_a_category(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $household = $this->starter('Shopping › Household');
        $costco = $this->typed($this->account(), '2026-03-04', '-213.58', 'Costco', $groceries);
        app(SplitService::class)->split($costco, [
            new SplitLine($groceries->id, Money::of('-168.59')),
            new SplitLine($household->id, Money::of('-44.99')),
        ]);

        $category = $this->categoryFact($this->get(route('transactions.delete', $costco))->assertOk()->getContent());

        $this->assertStringNotContainsString('Needs a category', $category);
        $this->assertStringContainsString('Split', $category);
        $this->assertStringContainsString('Groceries', $category);
        $this->assertStringContainsString('−$168.59', $category);
        $this->assertStringContainsString('Household', $category);
        $this->assertStringContainsString('−$44.99', $category);
    }

    public function test_a_split_line_with_no_category_still_says_so(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $costco = $this->typed($this->account(), '2026-03-04', '-213.58', 'Costco', $groceries);
        app(SplitService::class)->split($costco, [
            new SplitLine($groceries->id, Money::of('-168.59')),
            new SplitLine(null, Money::of('-44.99')),
        ]);

        $category = $this->categoryFact($this->get(route('transactions.delete', $costco))->assertOk()->getContent());

        $this->assertStringContainsString('Split', $category);
        $this->assertStringContainsString('Groceries', $category);
        $this->assertStringContainsString('Needs a category', $category);
    }

    public function test_an_unsplit_transaction_is_unchanged(): void
    {
        $groceries = $this->starter('Food › Groceries');
        $account = $this->account();
        $shop = $this->typed($account, '2026-03-04', '-21.50', 'Corner shop', $groceries);
        $none = $this->typed($account, '2026-03-05', '-9.00', 'Kiosk', null);

        $this->assertSame($groceries->label(), trim($this->categoryFact($this->get(route('transactions.delete', $shop))->assertOk()->getContent())));
        $this->assertSame('Needs a category', trim($this->categoryFact($this->get(route('transactions.delete', $none))->assertOk()->getContent())));
    }

    /** The text of the facts list's "Category" entry. */
    private function categoryFact(string $html): string
    {
        $dd = $this->xpath($this->htmlDocument($html))->query('//dl[@class="facts"]/dt[normalize-space(.)="Category"]/following-sibling::dd[1]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $dd);

        return preg_replace('/\s+/u', ' ', $dd->textContent);
    }
}

<?php

namespace Tests\Feature\Reports;

use App\Accounts\AccountKind;
use App\Categories\CategoryService;
use App\Models\Account;
use App\Models\CategoryGroup;
use App\Money\Money;
use App\Transactions\TransferService;
use Carbon\CarbonImmutable;
use DOMElement;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Spending › Reports (Keep 0.3, plan decisions W8 and W9; mockup questions
 * WM8 to WM12): a seventh tab under Spending with the three reports as tabs,
 * each with a date range, the table behind its chart, a CSV file and no
 * Print button; the charts drawn on the server as SVG, colored by classes
 * only, with a title and a description, money out striped, and the month
 * that isn't over marked with an asterisk and drawn lighter.
 */
class ReportScreensTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
    }

    private function household(): void
    {
        $checking = $this->account('Juniper checking', AccountKind::Checking, '1000.00', '2026-07-31');
        $card = $this->account('Juniper card', AccountKind::Credit, '0', '2026-07-31');
        $groceries = $this->starter('Food › Groceries');
        $pay = $this->starter('Income › Paycheck');
        $fuel = $this->starter('Transportation › Fuel');
        $this->typed($checking, '2026-08-01', '2000.00', 'Paycheck', $pay);
        $this->typed($checking, '2026-08-03', '-120.50', 'Grocer', $groceries);
        $this->typed($checking, '2026-09-04', '-80.25', 'Grocer', $groceries);
        $this->typed($checking, '2026-09-05', '-40.00', 'Fuel stop', $fuel);
        $this->typed($card, '2026-10-02', '-15.75', 'Grocer', $groceries);
        $this->typed($checking, '2026-10-03', '-9.99', 'Unknown shop');
        // A transfer counts in neither money in nor money out.
        app(TransferService::class)->add($checking, $card, '2026-10-10', Money::of('15.75'));
    }

    public function test_reports_is_a_tab_under_spending_with_the_three_reports_as_tabs(): void
    {
        $this->household();
        $doc = $this->xpath($this->htmlDocument($this->get(route('spending'))->assertOk()->getContent()));
        $tab = $doc->query('//nav[@aria-label="Spending"]//a[normalize-space()="Reports"]');
        $this->assertSame(1, $tab->length);
        $this->assertSame(route('reports.spending'), $tab->item(0)->getAttribute('href'));

        foreach (['reports.spending' => 'Spending by category', 'reports.in-out' => 'Money in and out', 'reports.net-worth' => 'Net worth'] as $name => $label) {
            $x = $this->xpath($this->htmlDocument($this->get(route($name))->assertOk()->getContent()));
            $this->assertSame('Reports', trim($x->query('//nav[@aria-label="Spending"]//a[@aria-current="page"]')->item(0)->textContent), $name);
            $this->assertSame(['Spending by category', 'Money in and out', 'Net worth'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($x->query('//nav[@aria-label="Reports"]//a'))));
            $this->assertSame($label, trim($x->query('//nav[@aria-label="Reports"]//a[@aria-current="page"]')->item(0)->textContent));
            // The date range is a plain GET form; there is no Print button, only the browser's Print.
            $this->assertSame(1, $x->query('//form[@method="get"]//select[@name="from"]')->length);
            $this->assertSame(1, $x->query('//form[@method="get"]//select[@name="to"]')->length);
            $this->assertSame(0, $x->query('//button[contains(., "Print")]')->length);
            $this->assertStringContainsString("use your browser's Print", $x->document->textContent);
            // The table behind the chart, and its file.
            $this->assertGreaterThan(0, $x->query('//table[contains(@class, "report-table")]')->length);
            $csv = $x->query('//a[normalize-space()="Export as CSV"]')->item(0);
            $this->assertNotNull($csv);
            $this->assertStringContainsString('format=csv', $csv->getAttribute('href'));
        }
    }

    public function test_the_charts_are_server_drawn_svg_colored_by_classes_with_a_title_and_a_description(): void
    {
        $this->household();

        foreach (['reports.in-out', 'reports.net-worth', 'reports.spending', 'home'] as $name) {
            $html = $this->get(route($name))->assertOk()->getContent();
            $x = $this->xpath($this->htmlDocument($html));
            $charts = $x->query('//figure[contains(@class, "chart")]//svg');
            $this->assertGreaterThan(0, $charts->length, $name);
            $this->assertSame(0, $x->query('//main//svg//*[@style] | //main//svg[@style] | //main//svg//*[@fill] | //main//svg//*[@stroke] | //main//svg//*[@color]')->length, "{$name}: colors come from classes only");
            $this->assertSame(0, $x->query('//script[not(@src)]')->length);

            foreach ($x->query('//figure[contains(@class, "chart")]//svg[@role="img"]') as $svg) {
                /** @var DOMElement $svg */
                $ids = explode(' ', $svg->getAttribute('aria-labelledby'));
                $this->assertCount(2, $ids, $name);
                $this->assertSame('title', $x->query('//*[@id="'.$ids[0].'"]')->item(0)->nodeName);
                $this->assertSame('desc', $x->query('//*[@id="'.$ids[1].'"]')->item(0)->nodeName);
            }
        }

        // Money in solid, money out striped by a pattern; October, not over, has an asterisk and is lighter.
        $x = $this->xpath($this->htmlDocument($this->get(route('reports.in-out'))->getContent()));
        $this->assertSame(1, $x->query('//pattern[@id="keep-hatch"]')->length);
        $this->assertGreaterThan(0, $x->query('//rect[contains(@class, "bar-in")]')->length);
        $this->assertGreaterThan(0, $x->query('//rect[contains(@class, "bar-out")]')->length);
        $this->assertSame(4, $x->query('//rect[contains(@class, "partial")]')->length, 'October in and out, in the wide and the narrow chart');
        // The words are text beside and under the drawing, not inside it, so they read and are checked as text.
        $this->assertSame(0, $x->query('//svg//text')->length);
        $this->assertSame('Oct*', trim($x->query('//ol[@class="chart-months"]/li[last()]')->item(0)->textContent));
        $this->assertSame(['$2,000', '$1,500', '$1,000', '$500', '$0'], array_map(static fn (DOMElement $li): string => trim($li->textContent), iterator_to_array($x->query('//ol[@class="chart-axis"]/li'))));
        $this->assertStringContainsString('October 2026, to Oct 24', $x->document->textContent);
        $this->assertStringContainsString('* October to the 24th.', $x->document->textContent);
    }

    public function test_money_in_and_out_leaves_transfers_out_and_spending_lists_what_needs_a_category(): void
    {
        $this->household();
        $range = ['from' => '2026-08', 'to' => '2026-10'];

        $this->get(route('reports.in-out', $range))->assertOk()
            ->assertSeeInOrder(['August 2026', '$2,000.00', '$120.50', '+$1,879.50'])
            ->assertSeeInOrder(['October 2026, to the 24th', '$0.00', '$25.74', "\u{2212}\$25.74"])
            ->assertSeeInOrder(['Three months', '$2,000.00', '$266.49', '+$1,733.51']);

        $this->get(route('reports.spending', $range))->assertOk()
            ->assertSeeInOrder(['Food', 'Groceries', '$120.50', '$80.25', '$15.75', '$216.50'])
            ->assertSeeInOrder(['Needs a category', '$9.99'])
            ->assertSeeInOrder(['Total', '$120.50', '$120.25', '$25.74', '$266.49']);

        $this->get(route('reports.net-worth', $range))->assertOk()
            ->assertSeeInOrder(['Aug 31, 2026', '$2,879.50', '+$1,879.50', 'Sep 30, 2026', '$2,759.25', "\u{2212}\$120.25", 'Oct 24, 2026', '$2,733.51', "\u{2212}\$25.74"]);
    }

    public function test_the_range_is_kept_within_the_months_that_have_transactions(): void
    {
        $this->household();

        // From after To: the two are swapped.
        $this->get(route('reports.in-out', ['from' => '2026-10', 'to' => '2026-08']))->assertOk()->assertSee('Three months');
        // Months outside the history, or not months at all: the default, from the first month to this one.
        $this->get(route('reports.in-out', ['from' => '1999-01', 'to' => '9999-12']))->assertOk()->assertSee('Three months')->assertDontSee('1999');
        $this->get(route('reports.in-out', ['from' => 'nope']))->assertOk()->assertSee('Three months');
        $x = $this->xpath($this->htmlDocument($this->get(route('reports.in-out'))->getContent()));
        $this->assertSame(['2026-08', '2026-09', '2026-10'], array_map(static fn (DOMElement $o): string => $o->getAttribute('value'), iterator_to_array($x->query('//select[@name="from"]/option'))));
        $this->assertSame('2026-10', $x->query('//select[@name="to"]/option[@selected]')->item(0)->getAttribute('value'));
    }

    public function test_the_report_files_are_formula_safe(): void
    {
        $this->household();
        $odd = app(CategoryService::class)->add(CategoryGroup::query()->where('name', 'Food')->sole(), '=Snacks');
        $account = Account::query()->where('name', 'Juniper checking')->sole();
        $this->typed($account, '2026-10-04', '-3.00', 'Corner shop', $odd);

        $response = $this->get(route('reports.spending', ['format' => 'csv']))->assertOk();
        $this->assertSame('attachment; filename="keep-spending-by-category-2026-08-to-2026-10.csv"', $response->headers->get('Content-Disposition'));
        $file = (string) $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $file);
        $this->assertStringContainsString("\r\nFood,'=Snacks,0.00,0.00,3.00,3.00\r\n", $file);
        $this->assertStringContainsString("\r\nNeeds a category,,0.00,0.00,9.99,9.99\r\n", $file);
    }

    public function test_reports_with_no_history_say_so(): void
    {
        $this->account('Juniper checking');

        $this->get(route('reports.spending'))->assertOk()->assertSee('Nothing to show yet');
        $this->get(route('reports.in-out'))->assertOk()->assertSee('Nothing to show yet');
        $this->get(route('reports.net-worth'))->assertOk();
    }
}

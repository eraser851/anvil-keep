<?php

namespace Tests\Feature\Reports;

use App\Accounts\AccountKind;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Printing a report (Keep 0.3, W8) uses the shared print stylesheet (packages/ui,
 * print.css): ink on white in every theme, the navigation and the buttons left out,
 * tables whole, and one printed line at the top from the shared layout. Keep adds
 * only what is its own: the report's name and range, and the charts in ink.
 */
class ReportPrintTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_stylesheet_takes_the_shared_print_rules_before_keeps_own(): void
    {
        $app = (string) file_get_contents(resource_path('css/app.css'));
        $components = strpos($app, "packages/ui/resources/css/components.css'");
        $print = strpos($app, "packages/ui/resources/css/print.css'");
        $keep = strpos($app, "'./keep.css'");

        $this->assertNotFalse($print, 'app.css does not import the shared print stylesheet');
        $this->assertTrue($components < $print && $print < $keep, 'the shared print rules come after the components and before keep.css');
    }

    public function test_keep_does_not_repeat_the_shared_print_rules(): void
    {
        $keep = (string) file_get_contents(resource_path('css/keep.css'));

        // The shared stylesheet hides .print-only on a screen and shows it on paper, keeps a
        // table's head on every sheet, styles the printed line and lets a table run whole.
        $this->assertDoesNotMatchRegularExpression('/\.print-only\s*\{/', $keep);
        $this->assertDoesNotMatchRegularExpression('/\.print-line\s*\{/', $keep);
        $this->assertDoesNotMatchRegularExpression('/thead\s*\{\s*display:\s*table-header-group/', $keep);
        $this->assertDoesNotMatchRegularExpression('/\.table-wrap\s*\{\s*overflow:\s*visible/', $keep);

        // The charts' ink stays Keep's.
        $this->assertMatchesRegularExpression('/@media print\s*\{[^@]*\.chart \.bar-out/s', $keep);
    }

    public function test_a_report_has_one_printed_line_and_its_name_and_range(): void
    {
        $account = $this->account('Everyday Checking', AccountKind::Checking, '1000', '2026-05-31');
        $this->typed($account, '2026-06-02', '-25.00', 'Corner Market');

        $xpath = $this->xpath($this->htmlDocument($this->get(route('reports.in-out', ['from' => '2026-06', 'to' => '2026-07']))->assertOk()->getContent()));

        $lines = $xpath->query('//*[contains(concat(" ", @class, " "), " print-line ")]');
        $this->assertSame(1, $lines->length, 'one printed line, the shared layout\'s');
        $this->assertStringContainsString('Anvil Keep · Printed ', $lines->item(0)->textContent);

        $title = $xpath->query('//*[contains(concat(" ", @class, " "), " report-print-title ")]');
        $this->assertSame(1, $title->length);
        $this->assertStringStartsWith('Money in and out, ', trim($title->item(0)->textContent));
        $this->assertStringContainsString('print-only', $title->item(0)->getAttribute('class'));
    }
}

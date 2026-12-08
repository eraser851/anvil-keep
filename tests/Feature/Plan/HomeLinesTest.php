<?php

namespace Tests\Feature\Plan;

use App\Accounts\AccountKind;
use App\Models\RecurringItem;
use App\Money\Money;
use App\Plan\CashFlow\CashFlow;
use App\Plan\Gauge\Gauge;
use App\Recurring\RecurringService;
use App\Recurring\Rhythm;
use App\Support\Show;
use Carbon\CarbonImmutable;
use DOMElement;
use DOMXPath;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\TestCase;

/**
 * Keep 0.4, step 11: Home's two lines (X18, X8, X4; mockup XM1). "What needs
 * doing" leads with the low-balance warning, when there is one, and the
 * emergency-fund gauge's line; Home gains no chart. The fixture's figures
 * come from HouseholdPlan/expected.json (cash flow's 30 days with everyday
 * spending, as the Cash flow tab opens; the gauge on October 24).
 */
class HomeLinesTest extends TestCase
{
    use BuildsThePlan;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_home_leads_with_the_warning_and_the_gauge_from_the_fixture(): void
    {
        $this->buildThePlan();
        $expected = $this->planExpected();
        $warning = $expected['cashflow']['d30']['accounts']['cash']['warning'];
        $this->assertNull($expected['cashflow']['d30']['accounts']['chk']['warning'], 'checking is never warned about in the fixture');
        $cash = $this->accounts['cash'];

        $html = $this->get(route('home'))->assertOk()->getContent();
        $x = $this->xpath($this->htmlDocument($html));
        $items = $this->items($x);

        // The two new lines first, then the 0.3 list ("need a category" next).
        $this->assertSame(
            sprintf('Wallet cash may go below your cushion on %s | Projected %s, below %s, from everyday spending. The warning is switched on for this cash account.',
                Show::monthDay($warning['date']), Money::ofMinor($warning['balance'])->format(), Money::ofMinor($warning['cushion'])->format()),
            $items[0],
        );
        $this->assertSame('Wallet cash may go below your cushion on Nov 22 | Projected $24.23, below $25.00, from everyday spending. The warning is switched on for this cash account.', $items[0]);
        $this->assertSame('Emergency fund: '.$expected['gauge']['months_covered'].' months of essentials | Target '.$expected['gauge']['target_months'].' months', $items[1]);
        $this->assertSame('Emergency fund: 1.7 months of essentials | Target 4 months', $items[1]);
        $this->assertStringContainsString('need a category', $items[2]);

        $links = $x->query('//ul[@class="todo"]/li//a');
        $this->assertSame(route('cash-flow', ['account' => $cash->id]), $links->item(0)->getAttribute('href'));
        $this->assertSame(route('gauge'), $links->item(1)->getAttribute('href'));

        // The page each leads to says the same figures.
        $this->get($links->item(0)->getAttribute('href'))->assertOk()->assertSee('Wallet cash: Nov 22, $24.23, below your cushion of $25.00.');
        $this->get(route('gauge'))->assertOk()->assertSee('1.7 months');

        // No new chart on Home: still only the six months in and out.
        $this->assertSame(1, $x->query('//main//figure[contains(@class, "chart")]')->length);
        $this->assertStringNotContainsString('class="gauge"', $html);
    }

    public function test_without_a_warning_or_a_target_the_lines_say_so(): void
    {
        $this->buildThePlan();
        $cashFlow = app(CashFlow::class);
        // Wallet cash's warning back to its kind's default (off for cash): no warning line.
        $cashFlow->saveAccount($this->accounts['cash']->refresh(), null, Money::ofMinor(2500), null);
        // No target for the emergency fund.
        $gauge = app(Gauge::class);
        $gauge->saveSettings($gauge->source(), $gauge->typed(), null);

        $items = $this->items($this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent())));

        $this->assertSame('Emergency fund: 1.7 months of essentials | No target set', $items[0]);
        $this->assertEmpty(array_filter($items, static fn (string $i): bool => str_contains($i, 'may go below')));
    }

    public function test_a_warning_below_zero_names_the_bill_and_the_gauge_waits_for_a_number(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $checking = $this->account('Checking', AccountKind::Checking, '100.00', '2026-01-01');
        app(RecurringService::class)->add([
            'name' => 'Rent', 'kind' => RecurringItem::BILL, 'payee' => 'Rent', 'account_id' => $checking->id,
            'transfer_account_id' => null, 'rhythm' => Rhythm::Monthly, 'amount' => Money::of('-150.00'), 'next_date' => '2026-11-01',
        ]);

        $x = $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()));
        $items = $this->items($x);

        $this->assertSame('Checking may go below zero on Nov 1 | Projected −$50.00, below zero, from Rent that day.', $items[0]);
        // No emergency fund marked: the gauge has no number, so no line.
        $this->assertEmpty(array_filter($items, static fn (string $i): bool => str_starts_with($i, 'Emergency fund')));
        $this->assertSame(route('cash-flow', ['account' => $checking->id]), $x->query('//ul[@class="todo"]/li//a')->item(0)->getAttribute('href'));
    }

    /** @return list<string> each line of "What needs doing": what, " | ", the detail, spaces collapsed */
    private function items(DOMXPath $x): array
    {
        $text = static fn (DOMElement $e): string => trim((string) preg_replace('/\s+/u', ' ', $e->textContent));

        return array_map(static fn (DOMElement $li): string => implode(' | ', array_map($text, iterator_to_array($x->query('./span', $li)))), iterator_to_array($x->query('//ul[@class="todo"]/li')));
    }
}

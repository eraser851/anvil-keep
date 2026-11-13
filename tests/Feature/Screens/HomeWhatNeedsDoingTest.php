<?php

namespace Tests\Feature\Screens;

use App\Accounts\AccountKind;
use App\Balances\Balances;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use Carbon\CarbonImmutable;
use DOMElement;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheYear;
use Tests\TestCase;

/**
 * Home in Keep 0.3 (the design critique of November 13; mockup home, WM13):
 * "What needs doing" first, with every kind of work (transactions that need
 * a category, bills not seen yet, categories over budget, a statement not
 * reconciled or not finished); then Cash, Credit cards and "Net worth", with
 * "Need a category" moved into the list; then six months of money in and
 * out as a chart drawn on the server.
 */
class HomeWhatNeedsDoingTest extends TestCase
{
    use BuildsTheYear;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_home_leads_with_what_needs_doing_then_net_worth_then_six_months_in_and_out(): void
    {
        $this->buildTheYear();
        $this->addTheYearsPlans();
        $need = app(Balances::class)->needCategory();
        $this->assertGreaterThan(1, $need);

        $html = $this->get(route('home'))->assertOk()->getContent();
        $x = $this->xpath($this->htmlDocument($html));

        // The list comes before the figures.
        $sections = array_map(static fn (DOMElement $s): string => (string) $s->getAttribute('class'), iterator_to_array($x->query('//main//section')));
        $this->assertStringContainsString('todo-panel', $sections[0]);
        $this->assertStringContainsString('stat-strip', $sections[1]);

        $items = array_map(static fn (DOMElement $li): string => preg_replace('/\s+/', ' ', trim($li->textContent)), iterator_to_array($x->query('//ul[@class="todo"]/li')));
        $this->assertContains($need.' transactions need a category', array_map(static fn (string $i): string => explode(' need a category', $i)[0].' need a category', $items));
        $this->assertNotEmpty(array_filter($items, static fn (string $i): bool => str_starts_with($i, 'Riverside YMCA not seen yet') && str_contains($i, 'Expected Oct 20')));
        $this->assertNotEmpty(array_filter($items, static fn (string $i): bool => str_starts_with($i, 'Entertainment is over its budget') && str_contains($i, 'By $26.25 in October')));

        $need = $x->query('//ul[@class="todo"]/li//a[contains(., "need a category")]')->item(0);
        $this->assertSame(route('spending', ['category' => 'none', 'month' => 'all']), $need->getAttribute('href'));

        // The figures: Cash, Credit cards and Net worth; "Need a category" is in the list now.
        $labels = array_map(static fn (DOMElement $p): string => trim($p->textContent), iterator_to_array($x->query('//section[contains(@class, "stat-strip")]/div/p')));
        $this->assertSame(['Cash', 'Credit cards', 'Net worth'], $labels);
        $this->assertStringNotContainsString('What you own less what you owe', $html);
        $this->assertStringContainsString('$11,953.20', $html);

        // Six months of money in and out, May to October.
        $desc = $x->query('//figure[contains(@class, "chart")]//svg//desc')->item(0);
        $this->assertNotNull($desc);
        $this->assertStringStartsWith('May 2026: in $6,425.94, out $6,031.44; June 2026', trim($desc->textContent));
        $this->assertStringContainsString('October 2026, to Oct 24: in $6,424.48, out $5,152.23.', trim($desc->textContent));
        // "Open the report", and the link in the chart's caption.
        $this->assertSame(2, $x->query('//a[@href="'.route('reports.in-out').'"]')->length);
    }

    public function test_a_statement_due_and_not_reconciled_is_on_the_list(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-20 12:00', 'UTC'));
        $card = $this->account('Juniper card', AccountKind::Credit, '0', '2026-08-31');
        $this->account('Juniper savings', AccountKind::Savings, '50.00', '2026-08-31');
        $service = app(ReconciliationService::class);
        $service->finish($service->start($card, '2026-09-18', Money::zero()));

        // Before the next statement's end, nothing is due.
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00', 'UTC'));
        $this->get(route('home'))->assertOk()->assertDontSee('statement isn&#039;t reconciled', false);

        $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $x = $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()));
        $link = $x->query('//ul[@class="todo"]/li//a[contains(., "Juniper card")]')->item(0);
        $this->assertNotNull($link);
        $this->assertSame("Juniper card: the October statement isn't reconciled", trim($link->textContent));
        $this->assertSame(route('reconcile.create', ['account' => $card->id]), $link->getAttribute('href'));
        $this->assertStringContainsString('Last reconciled to Sep 18', $x->query('//ul[@class="todo"]/li[a or .//a[contains(., "Juniper card")]]')->item(0)->textContent);
        // An account never reconciled isn't nagged about.
        $this->assertSame(0, $x->query('//ul[@class="todo"]/li//a[contains(., "Juniper savings")]')->length);
    }

    public function test_with_nothing_to_do_the_list_says_so(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->account('Juniper checking', AccountKind::Checking, '10.00', '2026-08-31');

        $this->get(route('home'))->assertOk()->assertSee('What needs doing')->assertSee('Nothing needs doing today.');
    }
}

<?php

namespace Tests\Feature;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Invest\ActivityService;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Money\Money;
use App\Support\Navigation;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The sidebar: the destinations, then Settings apart (mockup question KM3),
 * in the shared layout's shell, which draws them twice: in the sidebar, and in
 * the phone's menu, where the sidebar is not shown. Plan and Taxes left it in Keep 0.3 (W12;
 * see NotBuiltYetTest); Plan returns in Keep 0.4 (X18, mockup XM1), with
 * Goals, Cash flow and Debt as its tabs; Taxes returns in Keep 0.6, with
 * Year and Tags as its first tabs.
 */
class NavigationTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    private const ORDER = ['Home', 'Spending', 'Budget', 'Plan', 'Taxes', 'Settings'];

    private const ROUTES = ['home', 'spending', 'budget', 'plan', 'taxes', 'settings'];

    public function test_the_navigation_has_five_destinations_plus_settings_in_order(): void
    {
        $navigation = new Navigation;

        $this->assertSame(['Home', 'Spending', 'Budget', 'Plan', 'Taxes'], array_column($navigation->destinations(), 'label'));
        $this->assertSame('Settings', $navigation->settings()['label']);
        $this->assertSame(self::ORDER, array_column($navigation->all(), 'label'));
    }

    public function test_the_sidebar_links_are_real_anchors_to_named_routes_in_order(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()));
        $links = $xpath->query('//aside//nav[@aria-label="Main"]//a');

        $this->assertSame(6, $links->length);

        $labels = [];
        $hrefs = [];

        foreach ($links as $link) {
            /** @var DOMElement $link */
            $labels[] = trim($link->textContent);
            $hrefs[] = $link->getAttribute('href');
        }

        $this->assertSame(self::ORDER, $labels);
        $this->assertSame(array_map(fn (string $name): string => route($name), self::ROUTES), $hrefs);
    }

    public function test_the_first_five_links_are_the_destinations_and_settings_is_apart(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('home'))->getContent()));

        $this->assertSame(5, $xpath->query('//aside//nav[@aria-label="Main"]/ul[1]//a')->length);
        $this->assertSame(1, $xpath->query('//aside//nav[@aria-label="Main"]/ul[2]//a')->length);
        $this->assertSame('Settings', trim($xpath->query('//aside//nav[@aria-label="Main"]/ul[2]//a')->item(0)->textContent));
    }

    public function test_the_phones_menu_holds_the_same_links_as_the_sidebar(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('budget'))->assertOk()->getContent()));
        $links = static fn (string $in): array => array_map(
            static fn (DOMElement $a): array => [trim($a->textContent), $a->getAttribute('href'), $a->getAttribute('aria-current')],
            iterator_to_array($xpath->query($in.'//nav[@aria-label="Main"]//a')),
        );

        $this->assertCount(6, $links('//aside'));
        $this->assertSame($links('//aside'), $links('//details[@class="phone-menu"]'));
        $this->assertSame(2, $xpath->query('//nav[@aria-label="Main"]')->length);
    }

    public function test_every_page_carries_the_same_navigation(): void
    {
        foreach ([...self::ROUTES, 'accounts.index', 'imports.index', 'categories.index', 'appearance.edit'] as $name) {
            $links = $this->xpath($this->htmlDocument($this->get(route($name))->assertOk()->getContent()))->query('//aside//nav[@aria-label="Main"]//a');

            $labels = [];
            foreach ($links as $link) {
                $labels[] = trim($link->textContent);
            }

            $this->assertSame(self::ORDER, $labels, "Navigation differs on the {$name} page.");
        }
    }

    public function test_only_the_current_destination_is_marked_current(): void
    {
        $current = fn (string $url): array => array_map(
            static fn (DOMElement $a): string => trim($a->textContent),
            iterator_to_array($this->xpath($this->htmlDocument($this->get($url)->getContent()))->query('//aside//nav[@aria-label="Main"]//a[@aria-current="page"]')),
        );

        $this->assertSame(['Budget'], $current(route('budget')));
        $this->assertSame(['Spending'], $current(route('accounts.index')));
        $this->assertSame(['Spending'], $current(route('categories.index')));
        $this->assertSame(['Settings'], $current(route('appearance.edit')));
        $this->assertSame(['Settings'], $current(route('settings')));
    }

    public function test_plan_is_current_on_each_of_its_tabs_and_their_pages(): void
    {
        $current = fn (string $url): array => array_map(
            static fn (DOMElement $a): string => trim($a->textContent),
            iterator_to_array($this->xpath($this->htmlDocument($this->get($url)->assertOk()->getContent()))->query('//aside//nav[@aria-label="Main"]//a[@aria-current="page"]')),
        );

        foreach (['plan', 'goals.create', 'gauge', 'gauge.essential', 'cash-flow', 'cash-flow.choose', 'plan.debt', 'plan.debt.new', 'plan.investments.activity', 'plan.investments.activity.create', 'plan.investments.securities', 'plan.investments.securities.create', 'plan.investments.prices', 'plan.investments.prices.import', 'plan.investments.activity.import', 'plan.investments.activity.imports', 'plan.investments', 'plan.investments.gains', 'plan.investments.gains.unrealized', 'plan.investments.gains.summary', 'plan.investments.gains.received', 'plan.investments.gains.how'] as $name) {
            $this->assertSame(['Plan'], $current(route($name)), "Plan is not marked current on {$name}.");
        }

        // A holding's own page (Keep 0.5) is under Plan, with Holdings current in the second row.
        $account = app(AccountService::class)->add('Harborview Brokerage', AccountKind::Brokerage, Money::of('5000'), '2025-10-31');
        $security = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
        app(ActivityService::class)->add(['account_id' => $account->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $security->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);
        $holding = route('plan.investments.holding', [$account, $security]);
        $this->assertSame(['Plan'], $current($holding));
        $this->assertSame(['Holdings'], array_map(
            static fn (DOMElement $a): string => trim($a->textContent),
            iterator_to_array($this->xpath($this->htmlDocument($this->get($holding)->getContent()))->query('//nav[@aria-label="Investments"]//a[@aria-current="page"]')),
        ));

        // Bills' one-time items are Budget's, not Plan's, though cash flow counts them.
        $this->assertSame(['Budget'], $current(route('planned.create')));
    }

    public function test_the_brand_leads_home_and_is_not_a_sixth_link(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('home'))->getContent()));
        $brand = $xpath->query('//a[@class="brand"]');

        $this->assertSame(1, $brand->length);
        $this->assertSame('Anvil Keep', trim($brand->item(0)->textContent));
        $this->assertSame(route('home'), $brand->item(0)->getAttribute('href'));
        $this->assertSame(0, $xpath->query('//aside//nav[@aria-label="Main"]//a[@class="brand"]')->length);
    }
}

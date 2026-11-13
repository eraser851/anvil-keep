<?php

namespace Tests\Feature;

use App\Support\Navigation;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The sidebar: the destinations, then Settings apart (mockup question KM3),
 * in the shared layout's shell. Plan and Taxes left it in Keep 0.3 (W12;
 * see NotBuiltYetTest).
 */
class NavigationTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    private const ORDER = ['Home', 'Spending', 'Budget', 'Settings'];

    private const ROUTES = ['home', 'spending', 'budget', 'settings'];

    public function test_the_navigation_has_three_destinations_plus_settings_in_order(): void
    {
        $navigation = new Navigation;

        $this->assertSame(['Home', 'Spending', 'Budget'], array_column($navigation->destinations(), 'label'));
        $this->assertSame('Settings', $navigation->settings()['label']);
        $this->assertSame(self::ORDER, array_column($navigation->all(), 'label'));
    }

    public function test_the_sidebar_links_are_real_anchors_to_named_routes_in_order(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()));
        $links = $xpath->query('//nav[@aria-label="Main"]//a');

        $this->assertSame(4, $links->length);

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

    public function test_the_first_three_links_are_the_destinations_and_settings_is_apart(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('home'))->getContent()));

        $this->assertSame(3, $xpath->query('//nav[@aria-label="Main"]/ul[1]//a')->length);
        $this->assertSame(1, $xpath->query('//nav[@aria-label="Main"]/ul[2]//a')->length);
        $this->assertSame('Settings', trim($xpath->query('//nav[@aria-label="Main"]/ul[2]//a')->item(0)->textContent));
    }

    public function test_every_page_carries_the_same_navigation(): void
    {
        foreach ([...self::ROUTES, 'accounts.index', 'imports.index', 'categories.index', 'appearance.edit'] as $name) {
            $links = $this->xpath($this->htmlDocument($this->get(route($name))->assertOk()->getContent()))->query('//nav[@aria-label="Main"]//a');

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
            iterator_to_array($this->xpath($this->htmlDocument($this->get($url)->getContent()))->query('//nav[@aria-label="Main"]//a[@aria-current="page"]')),
        );

        $this->assertSame(['Budget'], $current(route('budget')));
        $this->assertSame(['Spending'], $current(route('accounts.index')));
        $this->assertSame(['Spending'], $current(route('categories.index')));
        $this->assertSame(['Settings'], $current(route('appearance.edit')));
        $this->assertSame(['Settings'], $current(route('settings')));
    }

    public function test_the_brand_leads_home_and_is_not_a_fifth_link(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('home'))->getContent()));
        $brand = $xpath->query('//a[@class="brand"]');

        $this->assertSame(1, $brand->length);
        $this->assertSame('Anvil Keep', trim($brand->item(0)->textContent));
        $this->assertSame(route('home'), $brand->item(0)->getAttribute('href'));
        $this->assertSame(0, $xpath->query('//nav[@aria-label="Main"]//a[@class="brand"]')->length);
    }
}

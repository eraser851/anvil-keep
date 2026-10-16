<?php

namespace Tests\Feature;

use App\Support\Navigation;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\TestCase;

class NavigationTest extends TestCase
{
    use ParsesHtml;

    private const ORDER = ['Home', 'Spending', 'Budget', 'Plan', 'Taxes', 'Settings'];

    private const ROUTES = ['home', 'spending', 'budget', 'plan', 'taxes', 'settings'];

    public function test_the_navigation_has_five_destinations_plus_settings_in_order(): void
    {
        $navigation = new Navigation;

        $this->assertSame(
            ['Home', 'Spending', 'Budget', 'Plan', 'Taxes'],
            array_column($navigation->destinations(), 'label'),
        );
        $this->assertSame('Settings', $navigation->settings()['label']);
        $this->assertSame(self::ORDER, array_column($navigation->all(), 'label'));
    }

    public function test_the_sidebar_links_are_real_anchors_to_named_routes_in_order(): void
    {
        $document = $this->htmlDocument($this->get(route('home'))->assertOk()->getContent());
        $xpath = $this->xpath($document);

        $this->assertSame(1, $xpath->query('//nav')->length);

        $links = $xpath->query('//nav[@aria-label="Main"]//a');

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
        $document = $this->htmlDocument($this->get(route('home'))->getContent());
        $xpath = $this->xpath($document);

        $this->assertSame(5, $xpath->query('//nav[@aria-label="Main"]/ul[1]//a')->length);
        $this->assertSame(1, $xpath->query('//nav[@aria-label="Main"]/ul[2]//a')->length);
        $this->assertSame('Settings', trim($xpath->query('//nav[@aria-label="Main"]/ul[2]//a')->item(0)->textContent));
    }

    public function test_every_page_carries_the_same_navigation(): void
    {
        foreach (self::ROUTES as $name) {
            $document = $this->htmlDocument($this->get(route($name))->assertOk()->getContent());
            $links = $this->xpath($document)->query('//nav[@aria-label="Main"]//a');

            $labels = [];
            foreach ($links as $link) {
                $labels[] = trim($link->textContent);
            }

            $this->assertSame(self::ORDER, $labels, "Navigation differs on the {$name} page.");
        }
    }

    public function test_only_the_current_page_is_marked_current(): void
    {
        $document = $this->htmlDocument($this->get(route('budget'))->getContent());
        $current = $this->xpath($document)->query('//nav[@aria-label="Main"]//a[@aria-current="page"]');

        $this->assertSame(1, $current->length);
        $this->assertSame('Budget', trim($current->item(0)->textContent));
    }

    public function test_the_brand_is_text_and_not_a_seventh_link(): void
    {
        $document = $this->htmlDocument($this->get(route('home'))->getContent());
        $brand = $this->xpath($document)->query('//p[@class="brand"]');

        $this->assertSame(1, $brand->length);
        $this->assertSame('Anvil Keep', trim($brand->item(0)->textContent));
        $this->assertSame(0, $this->xpath($document)->query('//p[@class="brand"]//a')->length);
    }
}

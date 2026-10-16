<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PagesTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function pages(): array
    {
        return [
            'Home' => ['home', '/', 'Home'],
            'Spending' => ['spending', '/spending', 'Spending'],
            'Budget' => ['budget', '/budget', 'Budget'],
            'Plan' => ['plan', '/plan', 'Plan'],
            'Taxes' => ['taxes', '/taxes', 'Taxes'],
            'Settings' => ['settings', '/settings', 'Settings'],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_page_returns_ok_with_a_heading_and_a_planned_marker(string $route, string $path, string $heading): void
    {
        $this->assertSame($path, route($route, absolute: false));

        $this->get(route($route))
            ->assertOk()
            ->assertSee("<h1>{$heading}</h1>", false)
            ->assertSee('<title>'.$heading.' - Anvil Keep</title>', false)
            ->assertSee('Planned');
    }

    public function test_there_are_exactly_six_pages(): void
    {
        $this->assertCount(6, self::pages());
    }
}

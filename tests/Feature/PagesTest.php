<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The two destinations that stay "Planned" (mockup question KM6; Budget is
 * real from Keep 0.2), and Settings, which leads to the shared platform's
 * settings pages.
 */
class PagesTest extends TestCase
{
    use RunsOnEngines;

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function planned(): array
    {
        return [
            'Plan' => ['plan', '/plan', 'Plan'],
            'Taxes' => ['taxes', '/taxes', 'Taxes'],
        ];
    }

    #[DataProvider('planned')]
    public function test_each_planned_page_has_its_heading_and_a_planned_marker(string $route, string $path, string $heading): void
    {
        $this->assertSame($path, route($route, absolute: false));

        $this->get(route($route))
            ->assertOk()
            ->assertSee("<h1>{$heading}</h1>", false)
            ->assertSee('<title>'.$heading.' · Anvil Keep</title>', false)
            ->assertSee('Planned');
    }

    public function test_budget_is_no_longer_planned(): void
    {
        $this->assertSame('/budget', route('budget', absolute: false));

        $this->get(route('budget'))
            ->assertOk()
            ->assertSee('<h1>Budget</h1>', false)
            ->assertSee('<title>Budget · Anvil Keep</title>', false)
            ->assertDontSee('Planned')
            ->assertSee('No budget yet');
    }

    public function test_taxes_states_what_it_is_and_is_not(): void
    {
        $this->get(route('taxes'))
            ->assertOk()
            ->assertSee('Anvil Keep will organize information and print forms. It is not tax advice and does not e-file.');
    }

    public function test_settings_leads_to_each_shared_settings_page(): void
    {
        $response = $this->get(route('settings'))->assertOk()->assertSee('<h1>Settings</h1>', false);

        foreach (['appearance.edit', 'branding.edit', 'export.show'] as $name) {
            $response->assertSee('href="'.route($name).'"', false);
        }
    }

    public function test_the_shared_settings_pages_open_in_keeps_shell(): void
    {
        foreach (['appearance.edit', 'branding.edit', 'export.show'] as $name) {
            $this->get(route($name))->assertOk()->assertSee('<nav class="main-nav" aria-label="Main">', false)->assertSee('Spending');
        }

        $this->get(route('branding.edit'))->assertSee('Household name');
    }

    public function test_signed_out_people_go_to_the_sign_in_page(): void
    {
        auth()->logout();

        foreach (['home', 'spending', 'accounts.index', 'imports.index', 'categories.index', 'budget', 'budget.setup', 'bills.index', 'recurring.index', 'rules.index', 'subscriptions', 'settings'] as $name) {
            $this->get(route($name))->assertRedirect(route('login'));
        }
    }
}

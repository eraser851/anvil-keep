<?php

namespace Tests\Feature;

use Tests\Concerns\ActsAsTheOwner;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Budget is real from Keep 0.2; Plan and Taxes left the navigation in Keep
 * 0.3 (W12, see NotBuiltYetTest), and Plan returned in Keep 0.4 (X18).
 * Settings leads to the shared platform's settings pages.
 */
class PagesTest extends TestCase
{
    use ActsAsTheOwner;
    use RunsOnEngines;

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

<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePrivacyPromiseTest extends TestCase
{
    public function test_home_shows_the_privacy_promise_near_the_top(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Your data stays on this computer.')
            ->assertSee('No telemetry. No ads.')
            ->assertSeeInOrder([
                '<h1>Home</h1>',
                'Your data stays on this computer.',
                'No telemetry. No ads.',
                'Planned',
            ], false);
    }

    public function test_home_shows_where_the_data_is_stored(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee(config('anvil.data_dir'));
    }

    public function test_home_shows_a_configured_data_location(): void
    {
        config(['anvil.data_dir' => '/srv/anvil-test-data/']);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<code>/srv/anvil-test-data</code>', false);
    }

    public function test_taxes_states_what_it_is_and_is_not(): void
    {
        $this->get(route('taxes'))
            ->assertOk()
            ->assertSee('Anvil Keep will organize information and print forms. It is not tax advice and does not e-file.');
    }
}

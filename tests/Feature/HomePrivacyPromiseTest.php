<?php

namespace Tests\Feature;

use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The scaffold's promise about the data folder, on Home (mockup question KM5),
 * with its wording unchanged.
 */
class HomePrivacyPromiseTest extends TestCase
{
    use RunsOnEngines;

    public function test_home_shows_the_privacy_promise(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Your data stays on this computer.')
            ->assertSee('No telemetry. No ads.');
    }

    public function test_home_shows_where_the_data_is_stored(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<code>'.e(config('anvil.data_dir')).'</code>', false);
    }

    public function test_home_shows_a_configured_data_location(): void
    {
        config(['anvil.data_dir' => $this->dataDirectory().DIRECTORY_SEPARATOR]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<code>'.e($this->dataDirectory()).'</code>', false);
    }
}

<?php

namespace Tests\Feature;

use Anvil\Core\Product;
use Anvil\Core\ProductDefinition;
use Anvil\Platform\Install\OrganizationStep;
use Anvil\Platform\Install\SetupSteps;
use Anvil\Ui\Palettes;
use App\Install\CurrencyStep;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep's identity on the shared platform (plan Part A item 3): product.json,
 * read through config/anvil.php.
 */
class AnvilConfigTest extends TestCase
{
    use RunsOnEngines;

    public function test_the_product_is_anvil_keep(): void
    {
        $product = ProductDefinition::load(base_path('product.json'));

        $this->assertSame('keep', $product->key);
        $this->assertSame('Anvil Keep', $product->name);
        $this->assertSame('anvil-keep', $product->id);
        $this->assertSame('anvil-keep', $product->dataFolder);
        $this->assertSame(48081, $product->port);
        $this->assertSame('glacier', $product->palette);
        $this->assertSame('#0a6d82', $product->accent);
        $this->assertSame([], $product->excludedTables);
        $this->assertSame(['currency' => ['currency' => 'USD']], $product->trialSetup);

        $this->assertSame('Anvil Keep', Product::name());
        $this->assertSame('keep', Product::key());
        $this->assertSame('anvil-keep', Product::id());
        $this->assertSame('household', Product::word('organization'));
        $this->assertSame('finances', Product::word('data'));
        $this->assertSame(48081, config('anvil.desktop.port'));
    }

    public function test_the_default_palette_is_glacier_and_is_one_of_the_eight(): void
    {
        $this->assertSame('glacier', Palettes::default());
        $this->assertSame(['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon'], Palettes::keys());
    }

    public function test_the_setup_steps_are_the_household_then_the_currency(): void
    {
        $this->assertSame(['business', 'currency'], SetupSteps::names());
        $this->assertInstanceOf(OrganizationStep::class, SetupSteps::all()[0]);
        $this->assertInstanceOf(CurrencyStep::class, SetupSteps::all()[1]);
    }

    public function test_the_navigation_view_is_keeps_own(): void
    {
        $this->assertSame('partials.navigation', config('anvil.views.navigation'));
    }

    public function test_the_page_carries_the_default_palette(): void
    {
        $this->get(route('home'))->assertOk()->assertSee('data-palette="glacier"', false);
    }
}

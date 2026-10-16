<?php

namespace Tests\Feature;

use Tests\TestCase;

class AnvilConfigTest extends TestCase
{
    public function test_the_default_palette_is_glacier_and_is_in_the_list(): void
    {
        $this->assertSame('glacier', config('anvil.palette'));
        $this->assertContains('glacier', config('anvil.palettes'));
    }

    public function test_the_palette_list_is_the_eight_themes_in_order(): void
    {
        $this->assertSame(
            ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon'],
            config('anvil.palettes'),
        );
    }

    public function test_the_product_settings_are_keeps(): void
    {
        $this->assertSame('keep', config('anvil.product'));
        $this->assertSame('#0a6d82', config('anvil.accent'));
        $this->assertNull(config('anvil.logo'));
        $this->assertSame(storage_path('app'), config('anvil.data_dir'));
    }

    public function test_the_page_carries_the_default_palette(): void
    {
        $this->get(route('home'))->assertSee('data-palette="glacier"', false);
    }
}

<?php

namespace Tests\Feature;

use Anvil\Core\ProductDefinition;
use Anvil\Platform\Http\Middleware\InstallGuard;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep's icon (Keep 0.2 plan, step 10; the shared platform's icons from Anvil
 * Books 0.5, R2 and R3): the finished files in resources/icons, named by
 * product.json and checked by the shared ProductDefinition, the favicon and the
 * web manifest served before setup too, and the icon on the pages.
 */
class ProductIconsTest extends TestCase
{
    use RunsOnEngines;

    public function test_every_icon_file_is_in_the_folder_product_json_names(): void
    {
        $product = ProductDefinition::load(base_path('product.json'));

        $this->assertSame('resources/icons', $product->iconFolder);
        $this->assertSame('#0b3a4a', $product->iconTile);
        $this->assertContains('anvil-keep-192.png', $product->iconFiles());
        $this->assertContains('favicon.ico', $product->iconFiles());

        foreach ($product->iconFiles() as $file) {
            $this->assertFileExists(base_path('resources/icons/'.$file));
        }
    }

    public function test_the_definition_refuses_a_png_of_the_wrong_size(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-keep-icons-'.bin2hex(random_bytes(4));
        File::copyDirectory(base_path('resources/icons'), $root.'/resources/icons');
        File::copy(base_path('product.json'), $root.'/product.json');

        try {
            $this->assertSame('#0b3a4a', ProductDefinition::load($root.'/product.json')->iconTile);

            File::copy($root.'/resources/icons/anvil-keep-16.png', $root.'/resources/icons/anvil-keep-192.png');

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('anvil-keep-192.png is 16 x 16 pixels, not 192 x 192');
            ProductDefinition::load($root.'/product.json');
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_favicon_icons_and_manifest_are_served(): void
    {
        $this->assertFileDoesNotExist(public_path('favicon.ico'), 'An empty public/favicon.ico would answer before the shared route.');

        $this->get('/favicon.ico')->assertOk()->assertHeader('Content-Type', 'image/x-icon');
        $this->get('/icons/anvil-keep.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get('/icons/anvil-keep-192.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/icons/README.md')->assertNotFound();

        $data = json_decode($this->get('/manifest.webmanifest')->assertOk()->getContent(), true);

        $this->assertSame('Anvil Keep', $data['name']);
        $this->assertSame('#0b3a4a', $data['theme_color']);
        $this->assertSame('/icons/anvil-keep-192.png', $data['icons'][0]['src']);
        $this->assertSame('512x512', $data['icons'][1]['sizes']);
    }

    public function test_every_page_links_the_icons_and_the_sidebar_shows_the_small_one(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="icon" href="/favicon.ico" sizes="32x32" >', $html);
        $this->assertStringContainsString('<link rel="icon" href="/icons/anvil-keep.svg" type="image/svg+xml" >', $html);
        $this->assertStringContainsString('<link rel="apple-touch-icon" href="/icons/anvil-keep-180.png" >', $html);
        $this->assertStringContainsString('<link rel="manifest" href="/manifest.webmanifest" >', $html);
        $this->assertStringContainsString('<img class="brand-icon" src="/icons/anvil-keep-small.svg" alt="" width="28" height="28">', $html);
    }

    public function test_the_error_pages_show_the_mark_and_the_tiled_icon(): void
    {
        $html = $this->get('/no/such/page')->assertNotFound()->getContent();

        $this->assertStringContainsString('src="/icons/anvil-keep-mark.svg"', $html);
        $this->assertStringContainsString('src="/icons/anvil-keep.svg"', $html);
    }

    public function test_the_icon_routes_are_open_before_setup(): void
    {
        $this->assertContains('favicon.ico', InstallGuard::OPEN_BEFORE_SETUP);
        $this->assertContains('manifest.webmanifest', InstallGuard::OPEN_BEFORE_SETUP);
        $this->assertContains('icons/*', InstallGuard::OPEN_BEFORE_SETUP);
    }
}

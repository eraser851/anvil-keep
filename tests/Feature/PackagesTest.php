<?php

namespace Tests\Feature;

use Anvil\Core\Product;
use Anvil\Platform\DataDirectory;
use Anvil\Ui\Palettes;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PackagesTest extends TestCase
{
    public function test_the_package_classes_autoload(): void
    {
        $this->assertTrue(class_exists(Product::class));
        $this->assertTrue(class_exists(Palettes::class));
        $this->assertTrue(class_exists(DataDirectory::class));
    }

    public function test_the_package_classes_resolve_from_the_container(): void
    {
        $this->assertInstanceOf(Product::class, $this->app->make(Product::class));
        $this->assertInstanceOf(Palettes::class, $this->app->make(Palettes::class));
        $this->assertInstanceOf(DataDirectory::class, $this->app->make(DataDirectory::class));
    }

    public function test_product_reads_its_name_and_key_from_config(): void
    {
        $product = $this->app->make(Product::class);

        $this->assertSame('Anvil Keep', $product->name());
        $this->assertSame('keep', $product->key());

        config(['anvil.name' => 'Renamed', 'anvil.product' => 'other']);

        $this->assertSame('Renamed', $product->name());
        $this->assertSame('other', $product->key());
    }

    public function test_palettes_reads_the_theme_keys_from_config(): void
    {
        $palettes = $this->app->make(Palettes::class);

        $this->assertCount(8, $palettes->keys());
        $this->assertSame('glacier', $palettes->default());
        $this->assertTrue($palettes->has('glacier'));
        $this->assertFalse($palettes->has('slate'));
    }

    public function test_data_directory_resolves_the_configured_folder(): void
    {
        config(['anvil.data_dir' => '/srv/anvil-test-data/']);

        $directory = $this->app->make(DataDirectory::class);

        $this->assertSame('/srv/anvil-test-data', $directory->path());
        $this->assertSame('/srv/anvil-test-data'.DIRECTORY_SEPARATOR.'backups', $directory->path('/backups/'));
    }

    public function test_data_directory_defaults_to_the_app_storage_folder(): void
    {
        $this->assertSame(
            rtrim(storage_path('app'), '/\\'),
            $this->app->make(DataDirectory::class)->path(),
        );
    }

    public function test_data_directory_refuses_an_empty_setting(): void
    {
        config(['anvil.data_dir' => '']);

        $this->expectException(RuntimeException::class);

        $this->app->make(DataDirectory::class)->path();
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function packages(): array
    {
        return [
            'core' => ['core', 'anvil/core', 'Anvil\\Core\\'],
            'ui' => ['ui', 'anvil/ui', 'Anvil\\Ui\\'],
            'platform' => ['platform', 'anvil/platform', 'Anvil\\Platform\\'],
        ];
    }

    #[DataProvider('packages')]
    public function test_each_package_declares_the_agreed_metadata(string $folder, string $name, string $namespace): void
    {
        $composer = json_decode(
            file_get_contents(base_path("packages/{$folder}/composer.json")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame($name, $composer['name']);
        $this->assertSame('AGPL-3.0-or-later', $composer['license']);
        $this->assertSame('0.1.0', $composer['version']);
        $this->assertSame('^8.3', $composer['require']['php']);
        $this->assertSame('^13.0', $composer['require']['illuminate/support']);
        $this->assertSame([$namespace => 'src/'], $composer['autoload']['psr-4']);
    }
}

<?php

namespace Tests\Feature;

use Anvil\Core\Product;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\PlatformServiceProvider;
use Anvil\Ui\Palettes;
use Anvil\Ui\UiServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shared packages (plan decision K1): a copy of Anvil Books' packages/core,
 * packages/platform and packages/ui at the commit packages/SHARED.lock names,
 * never edited in Keep. scripts/sync-shared.sh --check (in CI and the local CI
 * scripts) is the check; this test does the same comparison in PHP, so the
 * suite fails too when a file is changed by hand.
 */
class PackagesTest extends TestCase
{
    public function test_the_package_classes_autoload_and_their_providers_are_registered(): void
    {
        $this->assertTrue(class_exists(Product::class));
        $this->assertTrue(class_exists(Palettes::class));
        $this->assertTrue(class_exists(DataDirectory::class));
        $this->assertTrue($this->app->providerIsLoaded(UiServiceProvider::class));
        $this->assertTrue($this->app->providerIsLoaded(PlatformServiceProvider::class));
    }

    public function test_every_file_matches_the_lock_and_none_is_missing_or_extra(): void
    {
        $lock = (string) file_get_contents(base_path('packages/SHARED.lock'));
        $this->assertMatchesRegularExpression('/^commit [0-9a-f]{40}$/m', $lock);

        $expected = [];
        preg_match_all('/^([0-9a-f]{64})  (packages\/(?:core|platform|ui)\/.+)$/m', $lock, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $expected[$match[2]] = $match[1];
        }

        $this->assertMatchesRegularExpression('/^files '.count($expected).'$/m', $lock);
        $this->assertGreaterThan(200, count($expected));

        $actual = [];

        foreach (['core', 'platform', 'ui'] as $package) {
            $root = base_path('packages/'.$package);
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

            foreach ($items as $item) {
                $relative = 'packages/'.$package.'/'.str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));

                // Build output the packages' own .gitignore keeps out of git (the FrankenPHP work folders).
                if (preg_match('#^packages/platform/desktop/frankenphp/(work|out)/|/\.toolchain-verified$#', $relative) === 1) {
                    continue;
                }

                $actual[$relative] = hash_file('sha256', $item->getPathname());
            }
        }

        ksort($expected, SORT_STRING);
        ksort($actual, SORT_STRING);

        $this->assertSame([], array_keys(array_diff_key($actual, $expected)), 'Files in the shared packages that packages/SHARED.lock does not list.');
        $this->assertSame([], array_keys(array_diff_key($expected, $actual)), 'Files packages/SHARED.lock lists that are missing.');
        $this->assertSame([], array_keys(array_diff_assoc($actual, $expected)), 'Files in the shared packages that differ from packages/SHARED.lock. They are changed in Anvil Books, never in Keep.');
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
            (string) file_get_contents(base_path("packages/{$folder}/composer.json")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame($name, $composer['name']);
        $this->assertSame('AGPL-3.0-or-later', $composer['license']);
        $this->assertSame('0.1.0', $composer['version']);
        $this->assertSame('^8.3', $composer['require']['php']);
        $this->assertSame([$namespace => 'src/'], $composer['autoload']['psr-4']);
    }

    public function test_the_data_directory_is_the_configured_folder(): void
    {
        config(['anvil.data_dir' => '/srv/anvil-test-data/']);

        $this->assertSame('/srv/anvil-test-data', DataDirectory::path());
        $this->assertSame('/srv/anvil-test-data'.DIRECTORY_SEPARATOR.'backups', DataDirectory::path('/backups/'));
    }
}

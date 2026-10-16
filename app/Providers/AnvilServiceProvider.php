<?php

namespace App\Providers;

use Anvil\Core\Product;
use Anvil\Platform\DataDirectory;
use Anvil\Ui\Palettes;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\ServiceProvider;

class AnvilServiceProvider extends ServiceProvider
{
    /**
     * Register the shared Anvil package classes.
     */
    public function register(): void
    {
        $this->app->singleton(Product::class);
        $this->app->singleton(Palettes::class);
        $this->app->singleton(DataDirectory::class);
    }

    /**
     * Add an "Anvil" section to `php artisan about`.
     */
    public function boot(): void
    {
        AboutCommand::add('Anvil', fn () => [
            'Product' => $this->app->make(Product::class)->name(),
            'Product key' => $this->app->make(Product::class)->key(),
            'Default palette' => $this->app->make(Palettes::class)->default(),
        ]);
    }
}

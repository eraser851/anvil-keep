<?php

namespace App\Providers;

use Anvil\Platform\SettingsStore;
use App\Install\CurrencyStep;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->useCurrencyFromSettings();
    }

    /**
     * The currency chosen at setup (CurrencyStep, plan decision K7), from
     * settings.json in the data folder. Before setup, or for an install whose
     * settings name none, config/keep.php's (KEEP_CURRENCY, US dollars by
     * default) stays.
     */
    private function useCurrencyFromSettings(): void
    {
        $saved = (new SettingsStore)->read()['currency'] ?? null;

        if ($saved === null) {
            return;
        }

        try {
            config(['keep.currency' => (new CurrencyStep)->checkSetting($saved)]);
        } catch (InvalidArgumentException) {
            // A currency this version does not offer: the file was changed by hand. The default stays.
        }
    }
}

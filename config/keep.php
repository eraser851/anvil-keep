<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | One currency per install (plan decision K7), chosen at setup. US dollars
    | are the default. Every amount in the database is a whole number of the
    | currency's smallest unit (cents for US dollars), and every calculation in
    | the code is exact decimal math. Nothing converts between currencies.
    |
    | Changing this after money has been entered would change what the stored
    | numbers mean, so the setup wizard is the only place that sets it: its
    | currency step (App\Install\CurrencyStep) saves it in settings.json in the
    | data folder, and App\Providers\AppServiceProvider puts it here at every
    | start. KEEP_CURRENCY is only the default before setup.
    |
    */

    'currency' => env('KEEP_CURRENCY', 'USD'),

    /*
    |--------------------------------------------------------------------------
    | Transfer matching
    |--------------------------------------------------------------------------
    |
    | When you mark a transaction as a transfer, Keep looks in the other
    | account for the same amount the other way within this many days, and
    | offers the closest one (mockup question KM16).
    |
    */

    'transfer_match_days' => 5,

];

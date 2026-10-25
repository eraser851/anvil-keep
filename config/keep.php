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
    | numbers mean, so the setup wizard will be the only place that sets it.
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

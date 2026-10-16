<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Product name
    |--------------------------------------------------------------------------
    |
    | The name shown in the sidebar, page titles and `php artisan about`.
    | Brand strings are read from here so a rename never touches the code.
    |
    */

    'name' => env('ANVIL_PRODUCT_NAME', 'Anvil Keep'),

    /*
    |--------------------------------------------------------------------------
    | Product key
    |--------------------------------------------------------------------------
    |
    | The short key that identifies the product to shared code. This is not a
    | setting: the shared packages rely on it, so it is not read from the
    | environment.
    |
    */

    'product' => 'keep',

    /*
    |--------------------------------------------------------------------------
    | Logo
    |--------------------------------------------------------------------------
    |
    | A path to a logo image, relative to the public folder. Null shows the
    | product name as text.
    |
    */

    'logo' => null,

    /*
    |--------------------------------------------------------------------------
    | Accent color
    |--------------------------------------------------------------------------
    |
    | The install's accent color. The default is the light accent of the
    | default palette.
    |
    */

    'accent' => env('ANVIL_ACCENT', '#0a6d82'),

    /*
    |--------------------------------------------------------------------------
    | Default palette
    |--------------------------------------------------------------------------
    |
    | The theme a new browser opens in. It must be one of `palettes` below.
    |
    */

    'palette' => env('ANVIL_PALETTE', 'glacier'),

    /*
    |--------------------------------------------------------------------------
    | Palettes
    |--------------------------------------------------------------------------
    |
    | Every theme the product offers, in display order. Each one has a light
    | and a dark mode.
    |
    */

    'palettes' => [
        'harbor',
        'fern',
        'clay',
        'glacier',
        'orchid',
        'volt',
        'saffron',
        'lagoon',
    ],

    /*
    |--------------------------------------------------------------------------
    | Data directory
    |--------------------------------------------------------------------------
    |
    | The folder that holds this install's data files. The privacy promise on
    | the Home page shows this path.
    |
    */

    'data_dir' => env('ANVIL_DATA_DIR', storage_path('app')),

];

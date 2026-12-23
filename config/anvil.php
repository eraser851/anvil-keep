<?php

use Anvil\Core\ProductDefinition;
use Anvil\Core\ReleaseFile;
use Anvil\Platform\Install\OrganizationStep;
use App\Install\CurrencyStep;
use App\Vault\Vault;
use App\Vault\VaultKeyKeeper;

/*
|--------------------------------------------------------------------------
| Anvil Keep on the shared platform
|--------------------------------------------------------------------------
|
| What this product is comes from product.json (see ProductDefinition and
| Anvil Books' docs/shared-platform.md). The platform's own settings (the data
| folder, backups, updates, payments, the logo) and the design system's (the
| palettes) have their defaults in packages/platform/config/anvil.php and
| packages/ui/config/anvil.php; a key set here wins over them. Keep's own
| settings (the currency, transfer matching) are in config/keep.php.
|
*/

$product = ProductDefinition::load(dirname(__DIR__).DIRECTORY_SEPARATOR.'product.json');

return [

    /*
    |--------------------------------------------------------------------------
    | Product name
    |--------------------------------------------------------------------------
    |
    | The name shown to people using the application. A branded install can
    | change it with ANVIL_PRODUCT_NAME.
    |
    */

    'name' => env('ANVIL_PRODUCT_NAME', $product->name),

    /*
    |--------------------------------------------------------------------------
    | Product key and id
    |--------------------------------------------------------------------------
    |
    | "product" is a short, fixed identifier for the product, and "id" the one
    | in file and folder names. Neither is shown to users or meant to be
    | changed by an install.
    |
    */

    'product' => $product->key,

    'id' => $product->id,

    'summary' => $product->summary,

    /*
    |--------------------------------------------------------------------------
    | Version
    |--------------------------------------------------------------------------
    |
    | The version of this copy of the application, read from RELEASE.json in
    | the application folder ({"version": "0.1.0"}), which the desktop build
    | and the package build write. A checkout from the repository has no such
    | file, so its version is unknown (null). Backups and exports record it, a
    | restore refuses a backup made by another version, and the updater refuses
    | to install anything when this install does not know its own version.
    |
    */

    'version' => ReleaseFile::version(dirname(__DIR__).DIRECTORY_SEPARATOR.'RELEASE.json'),

    /*
    |--------------------------------------------------------------------------
    | Accent color
    |--------------------------------------------------------------------------
    |
    | The one accent color, as a hex value: Glacier's.
    |
    */

    'accent' => env('ANVIL_ACCENT', $product->accent),

    /*
    |--------------------------------------------------------------------------
    | Palette
    |--------------------------------------------------------------------------
    |
    | The palette used when a person has not chosen another: Glacier. The
    | available ones are listed in packages/ui/config/anvil.php ("palettes").
    |
    */

    'palette' => env('ANVIL_PALETTE', $product->palette),

    /*
    |--------------------------------------------------------------------------
    | Light and dark mode
    |--------------------------------------------------------------------------
    |
    | The mode used until a person chooses one: "light", "dark" or "system"
    | (follow the device).
    |
    */

    'theme' => env('ANVIL_THEME', $product->theme),

    /*
    |--------------------------------------------------------------------------
    | Words
    |--------------------------------------------------------------------------
    |
    | The product's words in the shared pages: "data" (your finances were
    | restored), "organization" (the household setup asks the name of) and
    | "prerelease" (a sentence on the setup page).
    |
    */

    'words' => $product->words,

    /*
    |--------------------------------------------------------------------------
    | Icons
    |--------------------------------------------------------------------------
    |
    | The product's icons (product.json's "icons"): the folder, relative to the
    | application, the tile color, and the files in it (checked when product.json
    | is read). The pages, the favicon and the web manifest use them.
    |
    */

    'icons' => [
        'folder' => $product->iconFolder,
        'tile' => $product->iconTile,
        'files' => $product->iconFiles(),
    ],

    /*
    |--------------------------------------------------------------------------
    | The desktop app
    |--------------------------------------------------------------------------
    |
    | The name of its data folder and its loopback port (48081, so Keep and
    | Books can run on one computer). The desktop build reads them from
    | product.json too.
    |
    */

    'desktop' => [
        'data_folder' => $product->dataFolder,
        'port' => $product->port,
    ],

    /*
    |--------------------------------------------------------------------------
    | Export and backups
    |--------------------------------------------------------------------------
    |
    | "excluded_tables": tables of this product's own that an export and a
    | backup leave out, each with the reason. Keep leaves none out: every one
    | of its tables (accounts, categories, transactions, imports and their
    | rows, the saved CSV columns, the remembered OFX ids and deletions, the
    | activity history, and from 0.2 the split lines, rules, budgets, recurring
    | items, the household's settings and the sample data's list, from 0.3 the
    | reconciliations, and from 0.4 the goals and their entries, the debts'
    | terms, the debt plans and their debts, the one-time expected items and
    | the attachments' rows, from 0.5 the securities, their prices, the
    | investment activity, the lots and sale pieces and the activity files'
    | columns, and from 0.6 the tax tags, their links and the tags taken
    | off, the tax payments and targets, the items typed by hand, the vault's
    | sealed key and stored files' rows, the tax documents and their links,
    | and the record of each package made) travels in every export and
    | backup.
    |
    | "file_stores": the stored files that travel with them (the shared
    | platform's FileStore; export format 2). Keep 0.4's attachments (plan
    | decision X15): files kept with a transaction, in the data folder's
    | "attachments" folder, named by their SHA-256. 10 MB is the largest new
    | file it takes; a file already stored always goes into a backup, and a
    | restore puts back whatever files the backup holds. From 0.6 that store
    | only holds files not yet encrypted (App\Vault\AttachmentUpgrade empties
    | it): Keep 0.6's vault (plan section B, Z7) keeps attachments and tax
    | documents encrypted in the "vault" folder, each named by the SHA-256 of
    | its encrypted bytes. Its limit is 10 MB of plain bytes once encrypted
    | (17 bytes more per 64 KiB: App\Vault\Vault::MAX_STORED_BYTES).
    |
    | "backup_secrets": what a backup carries inside its own encryption and
    | nowhere else (the shared platform's SealedSecrets): the vault's keys,
    | unsealed, so a backup restored into a new install opens every document
    | (App\Vault\VaultKeyKeeper). An export never carries them.
    |
    */

    'transfer' => [
        'excluded_tables' => $product->excludedTables,
        'file_stores' => [
            'attachments' => ['max_bytes' => 10485760],
            'vault' => ['max_bytes' => Vault::MAX_STORED_BYTES],
        ],
    ],

    'backup_secrets' => [
        'vault_key' => VaultKeyKeeper::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Where the source code is
    |--------------------------------------------------------------------------
    |
    | The project's address, and the address of one version's source with
    | {version} where the version goes, from product.json ("source"). Settings >
    | About links to it: the license gives everyone who uses the application the
    | right to its source. Null when the product names none.
    |
    */

    'source' => [
        'url' => $product->sourceUrl,
        'version_url' => $product->sourceVersionUrl,
    ],

    /*
    |--------------------------------------------------------------------------
    | Views of this application's own in the shared pages
    |--------------------------------------------------------------------------
    |
    | "navigation": the sidebar navigation of the shared layout: the five
    | destinations, then Settings. "settings_navigation": the Settings pages
    | this person may open, above each of them (Keep 0.7).
    |
    */

    'views' => [
        'navigation' => 'partials.navigation',
        'settings_navigation' => 'partials.settings-navigation',
    ],

    /*
    |--------------------------------------------------------------------------
    | Setup
    |--------------------------------------------------------------------------
    |
    | "steps": the setup wizard's steps after the owner step, in order: the
    | household, the platform's own, then the currency, Keep's own (plan
    | decision K7).
    |
    */

    'install' => [
        'steps' => [
            OrganizationStep::class,
            CurrencyStep::class,
        ],
    ],

];

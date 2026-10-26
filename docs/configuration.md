# Configuration

Status: describes 0.1, a pre-release.

Most settings live inside the app and are changed with a click: **Settings** leads to Appearance, Household, Backups, Updates and Export. A few are chosen at setup and kept in `settings.json` in the data folder: the database (unless the environment names one), the household's name and address, and the currency.

## The currency

An install has one currency (plan decision K7), chosen at setup: US dollars unless another is chosen (Canadian, Australian and New Zealand dollars, the euro, the British pound, the Mexican peso, the Indian rupee and the Japanese yen are offered). It cannot be changed afterwards, because every amount is stored in the currency's smallest unit, and Keep never converts between currencies. `KEEP_CURRENCY` is only the default before setup.

## The data folder

The data folder holds the install's own files: `install.json` (setup has finished), `settings.json` (it can hold a database password, so it is private and never committed), the application key, the backup key and backups, the logo, and statement files waiting between the steps of an import. It is `storage/app` in a checkout, `%LOCALAPPDATA%\anvil-keep` (Windows) or `~/.local/share/anvil-keep` (Linux) in the desktop app, or whatever `ANVIL_DATA_DIR` names. Home shows where it is.

## Settings in the environment

Low-level settings use names that start with `ANVIL_` (and one with `KEEP_`), in the environment or in a `.env` file. All are optional; `.env.example` lists them with their defaults:

| Setting | What it does |
|---|---|
| `ANVIL_PRODUCT_NAME` | The name shown in the sidebar and the page titles (default "Anvil Keep"). |
| `ANVIL_PALETTE`, `ANVIL_THEME`, `ANVIL_ACCENT` | The theme, light or dark mode and accent a new browser starts with (default Glacier, follow the device, #0a6d82). |
| `ANVIL_LOGO` | A logo path or address, instead of uploading one. |
| `ANVIL_DATA_DIR` | The data folder. It must be outside the web root (`public/`). |
| `ANVIL_BACKUP_*` | The backup key, folder, daily time, catch-up, retention and checks. See [backup and restore](backup-restore.md). |
| `KEEP_CURRENCY` | The currency before setup (default USD). |

What Keep is, as opposed to how one install is set up, is in `product.json` (name, ids, theme, desktop data folder and port, words) and is not meant to be changed by an install. See [architecture](architecture.md).

The app never asks you to put a password anywhere except where it says to.

See also: [branding and themes](branding-theming.md), [databases](databases.md), [security model](security-model.md).

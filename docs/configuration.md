# Configuration

Status: describes 0.1, a pre-release, with what 0.3 adds (the time zone, About, the owner-only pages, and the settings for an install reached from other computers), the vault folder and the application key's part in it, built for 0.6, and People and the documents passphrase, built for 0.7, both not released.

Most settings live inside the app and are changed with a click: **Settings** is one list that leads to General, Appearance, Household, People, Security, Documents passphrase, Backups, Imports, Updates, Export and About. All but Appearance, Imports and About are for the owner (the first account) only; anyone else who is signed in does not see them and gets a 403. A few are chosen at setup and kept in `settings.json` in the data folder: the database (unless the environment names one), the household's name and address, the time zone, and the currency. Settings › Security adds the app lock's minutes there (`lock_minutes`: 5, 15 or 60; no field when the lock is off, the default), and an export or a backup carries it.

## The currency

An install has one currency, chosen at setup: US dollars unless another is chosen (Canadian, Australian and New Zealand dollars, the euro, the British pound, the Mexican peso, the Indian rupee and the Japanese yen are offered). It cannot be changed afterwards, because every amount is stored in the currency's smallest unit, and Keep never converts between currencies. `KEEP_CURRENCY` is only the default before setup.

## The time zone

An install has one time zone, for everyone who uses it. It decides three things and nothing else: which date is "today" (the date a new transaction starts with, what is due today), which month is "this month" (the budget, Bills and the reports open on it), and the clock the times on a page are read on. Without it those follow UTC, so in a United States evening "today" is already tomorrow.

- **Setup asks for it** on the household step. The list starts at your browser's own time zone; with JavaScript off it starts at UTC and asks you to choose.
- **Settings › General** (owner only) changes it later, and shows the time it is there now, so a wrong choice is seen at once.
- **Nothing that is saved changes.** A date is stored as a plain date and a moment as a UTC timestamp, as before. Only "today", "this month" and the times shown follow the setting. An install from before 0.3 stays on UTC until the owner chooses a zone.
- **It travels with your data:** an export and a backup carry it, and an import or a restore keeps it.
- **The daily backup follows it** unless `ANVIL_BACKUP_TIMEZONE` names another clock: 02:30 is half past two at night where you are.

For developers: the one place that knows the time zone is the shared `Anvil\Core\Clock`, and `php scripts/check-clock.php` fails on code that asks the system clock instead (see [scripts](../scripts/README.md#the-clock-check)).

## The data folder

The data folder holds the install's own files: `install.json` (setup has finished), `settings.json` (it can hold a database password, so it is private and never committed), the application key (`app.key`, unless `APP_KEY` is set in the environment), the backup key and backups, the logo, statement files waiting between the steps of an import, and from 0.6 the `vault` folder, where tax documents and the files attached to transactions are kept encrypted (an install upgraded from 0.4 or 0.5 also has an `attachments` folder until its files are encrypted). The application key opens the vault, so someone who can read the whole data folder can open every document unless the key is set in the environment and kept elsewhere, or a documents passphrase is on (from 0.7, Settings › Documents passphrase; see [security model](security-model.md#the-vault)). It is `storage/app` in a checkout, `%LOCALAPPDATA%\anvil-keep` (Windows) or `~/.local/share/anvil-keep` (Linux) in the desktop app, or whatever `ANVIL_DATA_DIR` names. Home shows where it is, and so does Settings › About, for the owner. Keep it on the computer's own disk, not on a network drive or in a folder a sync program copies (see [databases](databases.md#keep-a-sqlite-database-on-the-computers-own-disk)). From 0.7 there may also be two empty files, `vault-keys.lock` and `vault-passphrase.lock`: they keep two requests from changing the vault's key, or working on a passphrase, at the same moment, and hold nothing.

## Settings in the environment

Low-level settings use names that start with `ANVIL_` (and one with `KEEP_`, and Laravel's `APP_KEY`), in the environment or in a `.env` file. All are optional; `.env.example` lists them with their defaults:

| Setting | What it does |
|---|---|
| `ANVIL_PRODUCT_NAME` | The name shown in the sidebar and the page titles (default "Anvil Keep"). |
| `ANVIL_PALETTE`, `ANVIL_THEME`, `ANVIL_ACCENT` | The theme, light or dark mode and accent a new browser starts with (default Glacier, follow the device, #0a6d82). |
| `ANVIL_LOGO` | A logo path or address, instead of uploading one. |
| `ANVIL_DATA_DIR` | The data folder. It must be outside the web root (`public/`). |
| `APP_KEY` | The application key. Not set: Keep makes one and keeps it in `app.key` in the data folder. The vault's keys are wrapped under it (from 0.6), so a different key can't open the documents already stored: don't change it on an install that has them (a backup restored into a new install is sealed again under that install's key). |
| `ANVIL_BACKUP_*` | The backup key, folder, daily time, catch-up, retention and checks. See [backup and restore](backup-restore.md). |
| `KEEP_CURRENCY` | The currency before setup (default USD). |
| `ANVIL_HOST` | The host names this install answers to, separated by spaces or commas. A request for any other name is refused with "421"; `127.0.0.1` and `localhost` are always answered. Not set: every name is answered. For an install behind a reverse proxy. |
| `ANVIL_TRUSTED_PROXIES` | The addresses, or ranges, of the reverse proxies in front of the app. Only they are believed about where a request came from, which the sign-in limit counts by. There is no "trust everyone". Not set: no proxy is believed. |
| `ANVIL_SQLITE_WAL` | `false` keeps SQLite's write-ahead logging off, `true` switches it on regardless. Not set: the app decides (on, on this computer's own disk). |

**How big a request may be:** 10 MB, except at the three addresses that take a large file (the restore and import pages of setup, and Settings › Updates). This is not a setting.

What Keep is, as opposed to how one install is set up, is in `product.json` (name, ids, theme, desktop data folder and port, words) and is not meant to be changed by an install. See [architecture](architecture.md).

The app never asks you to put a password anywhere except where it says to.

See also: [branding and themes](branding-theming.md), [databases](databases.md), [security model](security-model.md).

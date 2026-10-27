# Changelog

All notable changes to Anvil Keep are recorded in this file.

The format follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/). Version numbers will follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html), starting at 0.1.0. Everything before 1.0 is pre-release.

0.1.0-preview.1 is the first version: a private pre-release, built October 27, 2026 as Windows and Linux portable packages signed with a throwaway update key. Nothing has been published.

## [Unreleased]

## [0.1.0-preview.1] - 2026-10-27

The skeleton (plan 0.1): accounts, transactions, categories, transfers, OFX, QFX and CSV imports with duplicates for review and undo, balances, Home and Spending, on the shared platform (setup, sign-in, appearance, backups, export, updates, the desktop packages). It passed its suite on SQLite, MySQL 8.0.36 and MariaDB 11.8.9, CI on GitHub at `ad6abf3`, the desktop trial on GitHub (the folder, embedded and Windows jobs), and the Desktop packages workflow.

### Added

- **Keep on the shared platform** (plan Part A, decision K1): `packages/core`, `packages/platform` (with `desktop/`) and `packages/ui` are now a byte-for-byte copy of Anvil Books' shared packages at Books commit `2437906` (226 files), recorded with every file's SHA-256 in `packages/SHARED.lock`. `scripts/sync-shared.sh` (and its PowerShell twin, `sync-shared.ps1`) copies them from a named Books commit, read from git, and writes the lock; its `--check` mode fails on any file that differs, is missing or is extra, and runs in CI (`ci.yml`), in the local CI scripts and as a test. These packages are never edited in Keep. See [scripts/README.md](scripts/README.md#the-shared-packages-sync-and-check).
- **Keep's identity on the platform:** `product.json` (Anvil Keep, `anvil-keep`, Glacier, the desktop data folder `anvil-keep` and port 48081, the words "household" and "finances"), `config/anvil.php`, the platform's providers and `Wiring` in `bootstrap/`, the shared stylesheets and scripts, Keep's sidebar (the five destinations, then Settings), Books' error pages, and the platform's `/up`, setup wizard, sign-in, Settings › Appearance, Household, Backups, Updates and Export.
- **A setup step of Keep's own: the currency** (plan decision K7), US dollars by default, saved in `settings.json` and used from then on. The starter categories are added the first time someone opens Keep.
- **The screens** of the approved mockups: Home (with balances, and before any account exists); Spending with filters, the month's money in and out and the same by category; Accounts and an account's page (balance today and on any day, transactions with the balance after each); adding, editing, archiving, restoring and deleting accounts; adding, editing and deleting a transaction, with its history; transfers, added or marked, and unlinked; Categories (add, rename, retire, delete one never used, bring back); categorizing many at once; the whole import flow (choose a file, match an OFX or QFX file's accounts or a CSV file's columns with a preview, review the possible duplicates, the result with "Keep it after all", the imports history and undo); and Settings.
- **Backups and export carry Keep's tables** through the shared platform; `product.json` leaves none out.
- **Keep's desktop workflows:** `desktop-trial.yml` and `desktop-package.yml`, Keep's copies of Books' workflows, driven by Keep's `product.json`. The desktop trial passed on GitHub on `aefc9db` (October 26–27, 2026): the Linux folder, Linux embedded and Windows jobs, each with the backup and restore drill, and the folder and Windows jobs with the update trial. The package workflow has not run for Keep yet.
- Feature tests for every screen and flow, including the household of the mockups shown on the screens to the cent, the markup of every screen (no inline code, every field labelled), the setup wizard with the currency step, sign-in, the secure headers, and backups and export with Keep's tables. The whole suite (261 tests) passed on SQLite, MySQL 8.0.36 and MariaDB 11.8.9 on a developer's computer (October 25, 2026).
- **A twelve-month test fixture for 0.2** (tests only, no new features): the mockups' household from November 2025 to October 2026, built through Keep's own services from a year of statement files (`tests/Support/BuildsTheYear.php`, rows in `tests/Support/HouseholdYear/year.json`), with October exactly as the 0.1 fixture has it. `tests/Support/HouseholdYear/expectations.php` works out, without Keep's code, every month's money in and out by category and every account's balance (both checked by the suite now), and what 0.2 must show: split transactions, budgets with rollover, envelope mode's "To assign", which recurring items detection must and must not find, the subscriptions' costs and October's bill calendar (`expected.json`).

### Changed

- The schema fingerprint is now the shared platform's: `php artisan anvil:schema:fingerprint` replaces `keep:schema:fingerprint`, and the platform's `anvil_schema_fingerprint` table records it after every migration. `database/schema-fingerprint.json` was rewritten in the shared format (same 19 tables, new hash).
- Keep's own health check (`/up`) and its `AnvilServiceProvider` are gone: the platform's take their place.
- The Markdown link check no longer checks the links inside the shared packages (they point into Books' documentation); Books checks them.
- The documentation describes what 0.1 does instead of plans, and says what has run only in CI or not at all.

- The shared packages are synced from Anvil Books at `2437906` (226 files; one file changed since `5183fa2`, the Linux runner template `packages/platform/desktop/linux/run.sh.template`). Under the systemd user service, an update installed from Settings › Updates can now start the new version: the update helper leaves a one-time pass for the start it asks systemd for, and any other start while the update runs is still refused. Before, the new version refused to start and the update was rolled back.
- The sync at Anvil Books' `5183fa2` added the importer's fix for rows that point at each other, so a backup or an export of an install with a transfer (two transactions that each name the other) is restored and imported whole; it was refused before. It also added the router alias for the setup steps' guard, so Keep's own middleware aliases no longer drop it.
- Source Serif 4, JetBrains Mono and Atkinson Hyperlegible Next are bundled (`@fontsource`, the same versions as Books), so Settings › Appearance and the Fern, Volt and Saffron themes show them instead of the computer's own fonts.

- Keep's tables and the code that works with them, with no screens yet: accounts, categories in groups, transactions, transfers, imports and the activity history. Money is stored as whole cents and worked out with exact decimal math. See [docs/databases.md](docs/databases.md).
- Balances: each account's balance at the end of any day, Home's totals (cash, credit cards, what you own less what you owe), and a month's money in and out by category, with transfers left out and refunds lowering their own category.
- Transactions that can be added, edited and deleted, with every change kept in the history; transfers as linked pairs, with the other side found within five days or added by Keep; the starter categories, with rename, retire and delete for a category never used.
- Importing OFX 1.x, OFX 2.x, QFX and CSV statement files: a preview first, duplicates shown for review and never dropped silently, deleted rows remembered, CSV columns and date formats guessed with the reason and saved per account, OFX accounts matched by remembered bank ids, the bank's own balance compared, and an import undone as a whole at any time.
- Commands for a quick check from the command line: `keep:account:add`, `keep:import`, `keep:balances` and `keep:undo-import`.
- Sample statement files for the tests, made up, in `tests/fixtures/imports/`, and a test that builds the household of the approved screen mockups and checks every balance and total to the cent.

- A Laravel application skeleton for PHP 8.3 or newer, set up as "Anvil Keep". It has no finance features yet.
- The five destinations (Home, Spending, Budget, Plan and Taxes) plus Settings, as placeholder pages in a sidebar. Each one says what it is planned to do and is marked "Planned".
- A Home element that tells you your data stays on your computer and shows the folder it is kept in.
- Product settings in `config/anvil.php` (name, logo, accent color, default theme and data folder), with `ANVIL_` environment variable names in `.env.example`. The default theme is Glacier.
- Three internal packages, `packages/core`, `packages/ui` and `packages/platform`, as the starting places for shared code.
- A starter set of feature tests, and a test configuration meant to choose the database (SQLite, MySQL or MariaDB) with `ANVIL_TEST_DB`.
- The forbidden-content scan, as `scripts/scan-forbidden.ps1` and `scripts/scan-forbidden.sh`, described in `scripts/README.md`.
- A link checker for Markdown files, `scripts/check-links.php`.
- Editor and Git settings: `.editorconfig`, `.gitattributes` and `.gitignore`.
- The AGPL-3.0-or-later license text in `LICENSE`.
- Community files: `CONTRIBUTING.md`, `DCO`, `CODE_OF_CONDUCT.md` and `SECURITY.md`.
- GitHub issue forms (bug, feature, install problem), a link for private security reports, and a pull request template.
- Documentation stubs under `docs/`, including a features page and a taxes page. Each one is marked "Status: planned".
- Local check scripts, `scripts/ci-local.ps1` and `scripts/ci-local.sh`, that run the project's checks in order. On a developer machine they passed on SQLite, MySQL 8.0 and MariaDB 11.8.
- GitHub Actions workflows: `ci.yml` (the checks, plus the tests on PHP 8.3 and 8.4 against SQLite, MySQL 8.0 and MariaDB 11.8) and a placeholder `release.yml` that builds and publishes nothing. Dependabot settings for Composer, npm and the workflows. None of these has run on GitHub yet.
- Dependencies are resolved for PHP 8.3 (`config.platform.php` in `composer.json`), so the lowest supported PHP version can install them.

### Changed

- `README.md` now describes the pre-release scaffold and its planned install paths, and states that nothing is installable yet. It replaces the earlier planning README.

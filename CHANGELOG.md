# Changelog

All notable changes to Anvil Keep are recorded in this file.

The format follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/). Version numbers will follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html), starting at 0.1.0. Everything before 1.0 is pre-release.

No version has been released yet. This file lists only what exists in the repository now.

## [Unreleased]

### Added

- Keep's tables and the code that works with them, with no screens yet: accounts, categories in groups, transactions, transfers, imports and the activity history. Money is stored as whole cents and worked out with exact decimal math. See [docs/databases.md](docs/databases.md).
- Balances: each account's balance at the end of any day, Home's totals (cash, credit cards, what you own less what you owe), and a month's money in and out by category, with transfers left out and refunds lowering their own category.
- Transactions that can be added, edited and deleted, with every change kept in the history; transfers as linked pairs, with the other side found within five days or added by Keep; the starter categories, with rename, retire and delete for a category never used.
- Importing OFX 1.x, OFX 2.x, QFX and CSV statement files: a preview first, duplicates shown for review and never dropped silently, deleted rows remembered, CSV columns and date formats guessed with the reason and saved per account, OFX accounts matched by remembered bank ids, the bank's own balance compared, and an import undone as a whole at any time.
- Commands for a quick check until the screens exist: `keep:account:add`, `keep:import`, `keep:balances`, `keep:undo-import` and `keep:schema:fingerprint`.
- Sample statement files for the tests, made up, in `tests/fixtures/imports/`, and a test that builds the household of the approved screen mockups and checks every balance and total to the cent. The suite has run on SQLite; it has not yet run on MySQL or MariaDB with these tables.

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

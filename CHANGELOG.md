# Changelog

All notable changes to Anvil Keep are recorded in this file.

The format follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/). Version numbers will follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html), starting at 0.1.0. Everything before 1.0 is pre-release.

No version has been released yet. This file lists only what exists in the repository now.

## [Unreleased]

### Added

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

# Changelog

All notable changes to Anvil Keep are recorded in this file.

The format follows [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/). Version numbers will follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html), starting at 0.1.0. Everything before 1.0 is pre-release.

0.1.0-preview.1 is the first version: a private pre-release, built October 27, 2026 as Windows and Linux portable packages signed with a throwaway update key. Nothing has been published.

## [Unreleased]

### Added

- **Keep 0.2, spending and budget (steps 4 to 10 of `KEEP_0.2_PLAN.md`, being built; not released):**
  - **The tables:** seven new portable migrations on SQLite, MySQL and MariaDB: split lines; rules; who set each transaction's payee and category (the bank, tidy names, a rule or you) and the rule that did; budget amounts per month and category, rollover per category and envelope moves; recurring items, their occurrences and dismissals; the household's own settings (`keep_settings`); and the sample data's list of rows. `database/schema-fingerprint.json` is rewritten (29 tables). Backups and exports carry every new table (`product.json` still leaves none out; no two tables point at each other in a circle).
  - **Split transactions** (V4): two or more lines adding up exactly, either direction, never on a transfer; one summing function (`App\Balances\Lines`) counts each line in its category for Spending, the budget and Home; changing a split transaction's amount goes to a rebalance step (the largest line, another, a new line, or by hand); every change is in the history.
  - **Tidy payee names** (V5, VM14), on for new imports with the bank's text kept; Settings turns them off and tidies existing payees only on request.
  - **Rules that learn** (V6, VM12, VM13, VM15): the offer after a change by hand, Spending › Rules (in order, Up and Down, turn off, delete, what each set), "by rule" in the import review, "Apply to past" after a preview, your own choices never overwritten, every rule change in the history.
  - **Transfers found on import** (V7): a suggested link, never ticked; a rule can make a regular one automatic.
  - **Budgets** (V1 to V3, VM1 to VM4, VM19): the month by group with meters, setup (last month, the three-month average, or blank), rollover per category, envelope mode with "To assign" and moves, retired categories dropping out, and months before the first budget showing actuals only.
  - **Recurring detection** (V8, VM5 to VM8) with six rhythms, twice a month included; **What repeats** to confirm or dismiss; items added by hand, regular transfers included; **Subscriptions** (V9, VM9) with exact yearly costs; **Budget › Bills** (V10, VM10), the month grid and the list, and the next 30 days. A payment that is deleted, whose import is undone, or that no longer pays the item (a transfer unlinked, or a transaction moved to another account) is expected again (not seen yet) until it is back.
  - **Home's summary** (VM16), **sample data** (V11, VM17: the twelve-month fixture's household, loaded from Home's first run, "Sample data" on every page, removed in one step) and **Keep's engraved illustrations** on every empty state (VM18, inline in `currentColor`, under the strict CSP).
  - **A standing browser test** (`npm run test:browser`, adopted from Anvil Books' at `5b156ba`, with the development-only packages `playwright` 1.64.0, `playwright-core` 1.64.0 and `@axe-core/playwright` 4.13.0): it sets up a throwaway install, checks every empty state, loads the sample and checks every screen with axe-core's WCAG 2.2 AA rules, the focus indicator and the layout.
  - **Keep's icon** (step 10): a keyhole in an anvil on a deep teal tile, in `resources/icons` (named by `product.json`'s new `icons`, tile `#0b3a4a`, and checked at start), served at `/favicon.ico`, `/icons/<file>` and `/manifest.webmanifest`, and shown beside the name in the sidebar and on the sign-in, setup and error pages. The empty `public/favicon.ico` is gone, so the shared route answers. The desktop installers and menu entries get it with Anvil Books' next desktop step.
  - **Tests:** every 0.2 figure of `tests/Support/HouseholdYear/expected.json` is asserted through Keep's own code (`HouseholdYearPlansTest`): each month's budget against actual with rollover, envelope mode's "To assign", splits, detection's 14 proposals and nothing else, the subscriptions' costs ($1,540.48 a year), October's bill calendar, the next 30 days and Home's summary; the sample data has the same figures (`SampleDataTest`); and every new screen has its own tests, markup check and CSP check.

### Changed

- **The shared packages are synced from Anvil Books at `f5d4234`** (240 files; Books 0.5, part 1, and the Windows installer fix `380773c`): one focus outline on every control, errors tied to their fields with summaries that link to them, the skip link and landmarks on every page, forced colors, 24 px targets and tables that stack on phones; the accent ramp; Appearance's look for everyone (`appearance.json`); the dark-only Terminal and Hearth; Follow Omarchy; the product icons and the engraved illustrations' support; the split sign-in and setup pages; the sidebar's backup line; and the Windows installer compiling with Inno Setup 6.6 and newer. `product.json` gains `words.summary_accent` ("own", the word the sign-in panel sets in the accent) and `icons`; `config/anvil.php` passes the icons on.
- **Keep's illustrations go through the shared `Anvil\Ui\Illustration`** and its styles; Keep's own class only refuses a name that is not one of its nine drawings.
- **The browser test is brought up to Books' at `f5d4234`:** Terminal and Hearth (dark only), the checks axe cannot make (errors tied to their fields, linked summaries, the skip link and landmarks, 24 px targets), forced colors once per page, Appearance for someone who is not the owner, `--port=`, and a refusal to start on a port something else already holds. A text field's own words are now its placeholder: what someone typed, or a bank's payee, may run past the end of the field and scroll inside it, as in any field. CI runs it in a job of its own (`browser`): the sample on pull requests and branches, everything on `main`.
- **The docs and workflow headers say what has run:** CI passed on GitHub at `ad6abf3`, and the package workflow built `0.1.0-preview.1` there (October 27, 2026); the desktop trial passed at `aefc9db`.
- **Every error under a field is tied to it,** as on Anvil Books' pages: the message has an id, the field names it (`aria-describedby`) and is marked invalid, and a group of radio buttons names it on its fieldset. Nineteen messages in twelve of Keep's own forms were not; `ErrorsTiedToFieldsTest` sends each form with wrong answers and checks them.
- **Phones and narrow screens:** the box that ticks a transaction is a 24 px target, and the heading's "select every transaction" box, hidden with the heading row, is no longer a keyboard stop nobody can see; a long flag on Subscriptions ("Price rise: ...") wraps instead of pushing the table past its box; "Not used yet" on Categories wraps; and the arrow between a transfer's two accounts is drawn by the stylesheet.
- **Imported payees are tidied** (Keep 0.2, V5): a new import's payee is the bank's text cleaned ("Costco Whse"), with the bank's text kept beside it, unless the household turns it off in Settings. Payees from before stay as they are until you ask.
- **Budget is a real page** (Keep 0.2): the "Planned" placeholder is gone, and the setup page's pre-release sentence now says "Plans and taxes come in later versions."
- **Recurring detection has a sixth rhythm, twice a month** (mockup question VM6, approved October 27): `expectations.php` follows it, so detection now proposes 14 items in the fixture, the Emergency Fund's interest (on the 15th and the last day, about $10.92, next around October 31) among them; the mockups showed 13.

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

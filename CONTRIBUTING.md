# Contributing to Anvil Keep

Thank you for wanting to help. Anvil Keep is a pre-release (0.1), so this is a good time to shape it. Please read this page before you open a pull request. It is short, and it explains the rules that every change must follow.

By taking part you agree to follow the [Code of Conduct](CODE_OF_CONDUCT.md). To report a security problem, use [SECURITY.md](SECURITY.md), not a public issue.

## Before you start

- For anything bigger than a small fix, open an issue first and describe what you want to change. This saves you from building something that does not fit the plan.
- Keep each pull request small and about one thing.
- Do not add a new runtime dependency (a library the app needs in order to run) without an issue that explains why.

## Quick start

The project is a standard Laravel application. If a step fails, please say so in an issue.

You will need PHP 8.3 or newer, Composer, Node.js with npm, and Git.

```
git clone <repository-url>
cd anvil-keep
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
php artisan test
```

On Windows PowerShell, use `Copy-Item .env.example .env` instead of `cp`.

The default database is SQLite, so you do not need to install a database server to start. The `.env.example` file lists the settings. It never holds real secrets, and you must never commit your own `.env` file.

## The shared packages are changed in Anvil Books

`packages/core`, `packages/platform` and `packages/ui` are a byte-for-byte copy of Anvil Books' shared packages at one commit, recorded in `packages/SHARED.lock` (setup, sign-in, backups, export, updates, the desktop build, the themes and the page layouts). **Never edit a file in them here:** CI and the test suite fail on any file that differs from the lock. A change to them is made in Anvil Books, tested there, committed, and then brought into Keep with `bash scripts/sync-shared.sh --commit <commit>`. See [scripts/README.md](scripts/README.md#the-shared-packages-sync-and-check).

To change how a shared page looks in Keep only, put a view of the same name under `resources/views/vendor/anvil-ui/` or `resources/views/vendor/anvil-platform/`, and say why in the pull request.

## Tests run on three databases

Anvil Keep must work on SQLite, MySQL 8 and MariaDB 11.8. The rule for every change is:

- **The tests must pass on all three databases.** A change is not ready for review until they do.
- SQLite is the default and runs in memory. Choose another database with the `ANVIL_TEST_DB` environment variable (`sqlite`, `mysql` or `mariadb`), and point the usual `DB_` settings at a test database.
- Never run the tests against a database that holds real data. Use an empty database made for testing.
- Continuous integration (checks that run on GitHub, set up in `.github/workflows/ci.yml`) runs all three, on PHP 8.3 and 8.4, once for each pull request. A push to `main` runs the checks and the tests on SQLite only; the other databases run on pull requests, nightly when `main` changed, by hand, and before every release. Run the same checks yourself first with `scripts/ci-local.ps1` (Windows) or `scripts/ci-local.sh` (Linux): see `scripts/README.md`.
- The browser test's whole matrix (`npm run test:browser`; about 24 minutes as four parts run side by side with `--shard=1/4` to `4/4`) is run locally before each commit that touches a screen. CI runs only its sample on a pull request; the whole matrix runs on GitHub only when CI is started by hand with it asked for, and before a release.

If you cannot run MySQL or MariaDB, say so in your pull request, and a maintainer will run those two for you.

## Migrations

A migration is a script that changes the layout of the database.

- Write migrations with Laravel's schema builder, so one migration works on all three databases.
- Do not write SQL that only one database accepts. If a rule truly needs one database's own features, it belongs in a separate, optional "guard pack" folder for that database, not in a normal migration. Ask in an issue first.
- Add a new migration for each change. Never edit a migration that has been released.
- Keep invariants (rules that must always hold, such as "a transfer between your own accounts is never counted as spending") in application code, and test them.
- In your pull request, say what the migration does and whether it can lose data.

## Documentation

- Update the pages in [docs](docs/README.md) and the "Unreleased" section of [CHANGELOG.md](CHANGELOG.md) in the same pull request as the change.
- Write in plain English for people who are not programmers. Use short sentences, and explain any technical term the first time it appears. Avoid accounting jargon.
- Be honest about status. Do not describe something as built, installable, tested or released until it is. Mark plans as "planned". Do not promise dates.
- Write for a reader who was not there: say what is true now, not how it came about (no commit hashes, and no codes of decisions in the project's plans). The history belongs in the changelog. `php scripts/check-docs.php` catches the usual stale phrases and those codes, in CI too.
- Do not mention private names: no real people, businesses, hosts or database names, and no other finance, budgeting, tax or brokerage products. Use made-up examples. The one exception: another product may be named only to say which of its files Anvil Keep can read (for example on the import page and in the docs for importing), in plain words, with no claim about that product and no copy of its data, screens or code.
- Anywhere you write about taxes, keep to the wording in [docs/taxes.md](docs/taxes.md): Anvil Keep organizes information for you and your preparer. It is not tax advice, and it does not fill in or file tax forms.

## Use made-up data

Anvil Keep is about personal money, so be extra careful. Test data, sample data, screenshots and examples must be invented. Never put in a real name, address, account or card number, identification number, pay stub, bank statement or tax document, even a "harmless" one. Imports in tests use small made-up files.

## Sign off your commits (DCO)

We use the [Developer Certificate of Origin](DCO) (DCO) instead of a contributor agreement. It is a short statement that you wrote your contribution, or that you have the right to submit it, under this project's license. You keep your own copyright.

You agree to the DCO by adding a `Signed-off-by` line to every commit. Git does it for you:

```
git commit -s -m "Describe the change"
```

That adds a line such as `Signed-off-by: Your Name <you@example.com>`, using the name and email set in your Git settings. Use your real name.

If you forgot, fix the last commit with `git commit --amend -s --no-edit`. To fix several commits, use `git rebase --signoff` against the branch you started from. A pull request with unsigned commits will not be merged: CI checks every commit of a pull request for the line (`php scripts/check-signoff.php`; run it yourself with `php scripts/check-signoff.php origin/main HEAD`).

By contributing, you agree that your work is licensed under AGPL-3.0-or-later, the same as the project (see [LICENSE](LICENSE)).

## Code style

PHP code follows the Laravel style, checked with [Laravel Pint](https://laravel.com/docs/pint). Before you push:

```
vendor/bin/pint --test
```

To fix style problems automatically, run `vendor/bin/pint`. The [.editorconfig](.editorconfig) file sets indentation and line endings, and most editors read it.

## Non-negotiable review rules

These come from the project's principles. A pull request that breaks one will not be merged, however good the rest is.

1. **AI drafts only.** Any AI feature is optional, hidden until it is configured, and limited to drafts and suggestions. Code must never let AI save a figure, post a transaction, send, pay, file or delete anything. A person does those steps, every time.
2. **All math is done in code.** Money amounts and tax figures come from exact decimal math (the `brick/math` library). Never use floating-point numbers for money, not even for a quick calculation or a test, and never take a figure from an AI. Rounding rules must be explicit and tested.
3. **A strict Content Security Policy.** The app tells the browser to load code and styles only from itself. So: no inline scripts, no inline `style` attributes, no inline event handlers, and no remote assets of any kind (no CDN, no remote fonts, no outside images or scripts). Fonts and libraries are bundled with the app. Live changes to colors must use the browser's style API from the app's own script.
4. **No telemetry.** No analytics, no tracking, no ads, and nothing that sends data anywhere without the user clearly asking for it. An update check must be started by the user and must be documented.
5. **Local-first.** The user's data stays on their own machine by default. A feature that needs to send data elsewhere must be optional, off until the user turns it on, and clear about what it sends.
6. **Taxes: organize and print only.** Nothing may present Anvil Keep as giving tax advice or as filing a return electronically.

## Today comes from the shared clock

An install has a time zone of its own (Settings › General), and what is stored stays as it is: a plain date for a transaction, a UTC timestamp for a moment. So code never asks the system clock what "today" or "this month" is: `now()`, `today()`, `Carbon::now()` and `date()` say it is already tomorrow during a United States evening. Ask the shared clock instead, [`Anvil\Core\Clock`](packages/core/src/Clock.php), or Keep's helpers that read it: `DateOnly::today()` for today as a stored day, `Month::current()` for this month, `Clock::date()` for today's date as text, and `Clock::utc()` for a timestamp that is stored. `php scripts/check-clock.php` checks this, in CI too. A test of anything that depends on the date should try 11 p.m. in `America/Chicago`.

## Quantities and prices are exact text

A quantity of a security or a coin (up to 18 decimal places) and a price (up to 12) are stored as text in plain decimal form, because SQLite has no exact decimal column. Work with them as `App\Money\Quantity` and `App\Money\Price`, never as floats, and never add them up, compare them or sort them in SQL: a database would treat them as text ("10" before "9") or as floating-point numbers. A figure in money worked out from a quantity is rounded once, half up, to the cent. `php scripts/check-quantities.php` checks the SQL, in CI too.

## Check for forbidden content before you commit

Two copies of the same check, `scripts/scan-forbidden.ps1` (Windows PowerShell) and `scripts/scan-forbidden.sh` (bash), look for secrets, private files and private names. Run one before every commit:

```
bash scripts/scan-forbidden.sh
```

On Windows: `powershell -NoProfile -File scripts\scan-forbidden.ps1`. It must print `PASS`. Details, including how the private names list works, are in [scripts/README.md](scripts/README.md). The maintainer also runs it with the private list required, so a clean result on your computer is the first step, not the last.

## Check your links

If you changed any Markdown file, run `php scripts/check-links.php`. It checks that every relative link and image points at something that exists. It is described in [scripts/README.md](scripts/README.md).

## Pull requests

Fill in the pull request template. It asks what changed, which databases you ran the tests on, whether there is a migration, whether the docs are updated, and whether your commits are signed off.

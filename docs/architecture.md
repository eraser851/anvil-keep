# Architecture

Status: describes 0.1, a pre-release, with the code added for 0.2 to 0.7, built in this repository and not released.

Anvil Keep is a Laravel application (Laravel is a PHP framework) with pages built from Blade templates, assets built with Vite, and hand-written CSS. It runs on a shared platform that it has in common with its sibling, Anvil Books.

## The shared platform: a pinned copy from Anvil Books

`packages/core`, `packages/platform` (with `desktop/`) and `packages/ui` are the platform: the product definition, the schema fingerprint and the shared clock, which knows the install's time zone (core); the setup wizard, signing in, Settings › General (the time zone), Household (branding), Export, Backups, Updates and About, encrypted backups, export and import, the updater, the desktop scheduler, the health check at `/up`, the secure headers and the desktop build for Windows and Linux (platform); and the design system: the twelve themes, Terminal, Hearth and Custom, the accent ramp, the fonts, the icons and illustrations, the shell and the components, the page layouts and Settings › Appearance (ui).

They are made and changed in **Anvil Books only**. Keep holds a byte-for-byte copy of them at one Books commit, recorded with every file's SHA-256 in `packages/SHARED.lock`. `scripts/sync-shared.sh --commit REV` brings in a new commit; `scripts/sync-shared.sh --check` (in CI, in the local CI scripts, and as a test) fails on any file that differs, is missing or is extra. **A file in these packages is never edited in Keep.** See [scripts/README.md](../scripts/README.md#the-shared-packages-sync-and-check).

How Keep is wired to it, as Books is:

- `product.json` describes Keep: its name and ids (`keep`, `anvil-keep`), its theme (Glacier), its desktop data folder (`anvil-keep`) and port (48081, so Keep and Books can run on one computer), its words ("household", "finances"), the tables an export leaves out (none), and the answers the desktop trial gives Keep's own setup step. `config/anvil.php` reads it.
- `bootstrap/providers.php` lists Keep's provider, then the design system's and the platform's; `bootstrap/app.php` hands the middleware and the exception handling to `Anvil\Platform\Wiring`.
- `resources/css/app.css` and `resources/js/app.js` import the shared stylesheets and scripts, then Keep's own (`keep.css`, `keep.js`).
- Keep gives the platform its home page (the `home` route), its sidebar (`resources/views/partials/navigation.blade.php`: Home, Spending, Budget, Plan and Taxes, then Settings), its error pages (`resources/views/errors/`, from Books) and its own setup step: the currency (`App\Install\CurrencyStep`).

## Keep's own code

- `app/Money`: exact amounts (brick/math), whole cents in the database, the one currency of the install, and how amounts typed or in bank files are read.
- `app/Accounts`, `app/Categories`, `app/Transactions`, `app/Balances`, `app/Imports`, `app/History`: the domain services. Every screen goes through them; they hold the rules and the math.
- `app/Reports`: Spending › Reports and Home's chart (Keep 0.3): the reports from the one summing function's grouped month queries (`App\Balances\Lines`), and the charts' shapes worked out for inline SVG with integer math, colored by the stylesheet only.
- `app/Imports/Ofx` and `app/Imports/Csv`: tolerant readers for OFX 1.x and 2.x, QFX and CSV files, each refusal with a reason in plain words. A file waits in the data folder between the steps of an import (`App\Imports\PendingImports`).
- `app/Taxes`: the Taxes destination (Keep 0.6): tax tags and what adds them, the tax-year totals, payments and withholding, documents, and the year-end package (`App\Taxes\PackageMaker`, its PDF made with the shared platform's PDF service, dompdf, from `resources/views/taxes/package-pdf.blade.php` and `resources/pdf/package.css`).
- `app/People`: the people of a household (Keep 0.7): adding them, one-time codes, roles, turning off, and whose accounts are counted (`Whose`). What a role may do is held on every address by the middleware in `app/Http/Middleware` (`AdmitsHouseholdPeople`, `RefusesByRole`), before any record is looked up.
- `app/Vault`: the document vault (Keep 0.6): files encrypted with libsodium, each with its own key, wrapped by a vault key that is itself wrapped under a key made from the application key, the vault key carried in backups (`VaultKeyKeeper`), the upgrade that encrypts older attachments (`AttachmentUpgrade`, `php artisan keep:vault:upgrade`) and the check for files that can't be opened (`FileProblems`; `app/Http/Middleware/NamesDamagedStoredFiles.php` names the document or attachment on Settings › Backups and Export when the shared platform stops on a damaged file). With the documents passphrase (Keep 0.7): `Passphrase` turns it on and off and changes it, `PassphraseSetup` is the two steps of turning it on, `VaultUnlock` is an unlocked session (asked on every request by `app/Http/Middleware/LocksTheVault.php`), `PassphraseCheck` with `WrongTries` and `DerivationTurn` checks what was typed, `OldWraps` cleans the SQLite file, and `OlderBackups` removes the backups from before. Its pages are `DocumentsPassphraseController` (Settings › Documents passphrase) and `VaultUnlockController` (unlocking, on Taxes › Documents); `app/Http/LockedPage.php` is the one answer to a file asked for while the vault is locked, and `app/Http/SecretFields.php` names the boxes that are never trimmed or kept in the session. See [security model](security-model.md#the-vault).
- `app/Http/Controllers`: the screens. `app/Http/Middleware/EnsureStarterCategories.php` adds the starter categories the first time someone opens Keep, because setup must leave the database empty for a restore or an import.
- `resources/views`: the screens, on the shared layout (`anvil-ui::layouts.app`). No view has an inline script or style.
- `database/migrations`: Keep's tables, with the schema builder only. See [databases](databases.md).

## The tests

`tests/` holds Keep's suite: the domain services and the readers, the screens and flows (`tests/Feature/Screens`), the platform as Keep uses it (`tests/Feature/Platform`), and a fixture that builds the household of the approved screen mockups through the services and checks every balance and total to the cent (`tests/Support/BuildsTheHousehold.php`). The shared platform's own tests are Books'.

See also: [databases](databases.md), [security model](security-model.md), [CONTRIBUTING](../CONTRIBUTING.md).

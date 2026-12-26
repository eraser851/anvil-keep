# Scripts

## The forbidden-content scan

`scan-forbidden.ps1` (Windows PowerShell) and `scan-forbidden.sh` (bash) are two copies of the same safety check. Run one of them before every commit and before any push. It stops secrets, private files and private names from entering the repository.

### What it checks

It looks at every file git would commit or could add: the files git already tracks, plus new files that are not ignored. (Files that `.gitignore` hides, such as your local `.env`, are not checked, because git will not commit them. See `-IncludeIgnored` below.)

1. **File names.** It reports a file called `.env` or `.env.something` (but `.env.example` is fine), `*.pem`, `*.key`, `*.p12`, `*.pfx`, `id_rsa*`, `id_ed25519*`, `*.sqlite` and `*.bak`.
2. **File contents.** It reports private key blocks and the usual token formats: AWS access key IDs, live payment keys, Anthropic and other `sk-` API keys, GitHub tokens and Slack tokens.
3. **Private terms.** It reports any name or phrase from your private denylist (next section), in file contents and in file paths.

Skipped: the contents of binary files (a zero byte in the first 8 KB) and of files over 5 MB. Each skip is printed as a `NOTE:` line. File names and paths are still checked. The two scan scripts themselves are not checked for the secret patterns in item 2 (their own source spells the patterns out); they are still checked for names and for the denylist.

### How to run it

Run it from anywhere inside the repository. It finds the repository root itself.

- **Windows:** `powershell -NoProfile -File scripts\scan-forbidden.ps1`
  (If PowerShell refuses to run the file because of its execution policy, add `-ExecutionPolicy Bypass` to that one command.)
- **Linux, or Git Bash on Windows:** `bash scripts/scan-forbidden.sh`

You need git. The bash version also needs bash 4.4 or newer and GNU grep. Add `-RequireDenylist` (PowerShell) or `--require-denylist` (bash) when you want a missing denylist to be an error instead of a note; use it on your own machine. Add `-IncludeIgnored` or `--include-ignored` to also check the names of files that `.gitignore` hides (for example a stray `.env` or a `.sqlite` file). Folders that are ignored as a whole, such as `vendor/`, are not entered.

### What you see

One line per finding, then one summary line:

```
docs/notes.md:14: forbidden content (GitHub token)
config/server.pem:0: forbidden file name
FAIL: 2 findings.
```

A clean tree prints `PASS: no forbidden files or content in N files.` The number after the file name is the line; `0` means the problem is the file's name or path. The scan never prints the text it matched, so a log can be shared safely.

### The private denylist

The denylist is a plain text file of names and phrases that must never appear in this repository. It lives outside the repository, so the words never enter it, and **it is never committed**. By default the scan reads `.private/denylist.txt` in the folder that contains the repository (`<repository>/../.private/denylist.txt`). To use a different file, set the environment variable `ANVIL_DENYLIST` to its path.

Format, one entry per line:

- `# text` is a comment. Blank lines are ignored.
- A plain line is matched as literal text, ignoring upper and lower case.
- A line starting with `re:` is a regular expression (also ignoring case). Use it for patterns, such as a word followed by a changing number. Regular expressions are checked one line at a time.
- Entries are numbered from 1 in the order they appear, not counting comments and blank lines. A match is reported as `path:line: denylist entry #N`, so open the file and count down to entry N. If a term appears in a file path, that part of the path is shown as `***` in the output.

If the denylist is missing, the scan prints `NOTE: private denylist not found at <path>; private-term check skipped.` and carries on. Keep a backup of the denylist somewhere private; it is not in the repository.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Clean: no findings. |
| 1 | One or more findings. |
| 2 | Setup or usage error: unknown option, not a git repository, git missing, unreadable file, bad denylist, or a missing denylist when it is required. |

## The Markdown link checker

`check-links.php` finds broken links in the project's Markdown files. Run it after you change any `.md` file, and before a pull request.

### What it checks

It reads every `.md` file in the repository, except inside `vendor`, `node_modules` and `.git`. For each relative link and image, such as `[Install](docs/install/windows.md)` or `![Logo](docs/logo.png)`, it checks that:

1. the file or folder exists, with exactly the same upper and lower case as on disk (GitHub's servers care about case even when Windows does not);
2. if the link ends with an anchor, such as `docs/databases.md#schema-fingerprint` or `#license`, a heading or anchor with that name exists in the target Markdown file.

Skipped: web addresses (`https:`, `mailto:` and other schemes), code blocks, code spans and HTML comments, and the links inside the shared packages (`packages/core`, `packages/platform`, `packages/ui`), which are a copy of Anvil Books' files whose links point into Books' own documentation; Books checks them. Links from Keep's files into the packages are checked. It reads one line at a time, so a link split across two lines is not seen. Anchors in files that are not Markdown (for example a line number in a PHP file) are not checked.

### How to run it

From the repository root, with PHP 8.3 or newer on your PATH:

```
php scripts/check-links.php
```

It works the same on Windows, Linux and macOS. To check a different folder, add `--root DIR`.

### What you see

One line per broken link, then one summary line:

```
docs/faq.md:12: broken link "install/nope.md": no such file or folder
FAIL: 1 broken links (97 relative links checked in 24 Markdown files).
```

When all links work it prints `PASS: N relative links and images checked in M Markdown files; none broken.`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every relative link works. |
| 1 | One or more broken links. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no Markdown files were found. |

## The shared packages: sync and check

`sync-shared.sh` (bash) and `sync-shared.ps1` (Windows PowerShell) are two copies of the same script. They keep Anvil Keep's copy of the shared packages, `packages/core`, `packages/platform` (with its `desktop/` folder) and `packages/ui`, exactly as Anvil Books has them at one commit. The packages are made and changed in Anvil Books only. **Never edit a file in them in Keep:** make the change in Anvil Books, commit it there, and then sync again.

### What it does

- **Sync** (`--commit REV`, or `-Commit REV` in PowerShell): reads the three packages from the Anvil Books repository at that commit, tag or branch, **from git** (`git ls-tree` and `git cat-file`, never Books' working tree, and with no line-ending or export filter, so every file is byte for byte what Books committed). It replaces Keep's three folders with them, then writes `packages/SHARED.lock`: the source, the full commit id, the number of files, and every file's SHA-256 with its path, in byte order of the path. Then it runs the check below. By default Books' repository is `../anvil-books` beside this one; `--books DIR` (`-Books DIR`) names another.
- **Check** (`--check`, or `-Check`): compares the three packages with `packages/SHARED.lock`. A file whose SHA-256 differs is reported as `changed:`, a file the lock lists that is not there as `missing:`, and a file in the packages that the lock does not list as `extra:`. It looks at what git would commit (tracked files, and new files that are not ignored), or at every file when the folder is not a git working tree. It needs nothing but this repository, so it runs in CI.

`.gitattributes` marks the three packages `-text`, so git never changes their line endings on any computer and the hashes hold everywhere.

### How to run it

From anywhere inside the repository:

- **Check, Linux or Git Bash on Windows:** `bash scripts/sync-shared.sh --check`
- **Check, Windows PowerShell:** `powershell -NoProfile -File scripts\sync-shared.ps1 -Check`
- **Sync to a Books commit:** `bash scripts/sync-shared.sh --commit REV` (or `-Commit REV`), where REV is the Books commit to take. Review the change with `git diff --stat packages/` and run the whole suite before you commit it.

The test suite does the same comparison in PHP (`tests/Feature/PackagesTest.php`), so a hand edit fails the suite too.

### What you see

```
changed: packages/ui/src/Color.php
missing: packages/platform/src/AppKey.php
extra: packages/core/src/Extra.php
FAIL: 3 files in packages/core, packages/platform and packages/ui differ from packages/SHARED.lock (anvil-books fbedc9a): 1 changed, 1 missing, 1 extra. ...
```

A clean copy prints `PASS: 336 files in packages/core, packages/platform and packages/ui match packages/SHARED.lock (anvil-books fbedc9a).`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | The packages match the lock. |
| 1 | One or more files differ, are missing or are extra. |
| 2 | Setup or usage error: unknown option, no lock, a lock that cannot be read, git missing, or the commit not found in Books. |

## The workflow actions check

`check-actions.php` checks that the GitHub workflows name every third-party action by a full commit hash. Run it after you change a file in `.github/workflows`. It is Anvil Books' script, unchanged.

A workflow names the actions it runs on `uses:` lines. A name that ends in a tag, such as `someone/thing@v2`, is whatever that tag points at on the day of the run: whoever controls the action can move the tag, and the next release build would run their new code before anything is signed. A commit hash cannot be moved.

### What it checks

It reads every `.yml` and `.yaml` file in `.github/workflows`, and every `action.yml` under `.github/actions`. For each `uses:` line:

1. an action under `actions/` (GitHub's own) may be named by tag;
2. an action in this repository (`./...`) is fine as it is;
3. every other action, and every reusable workflow from another repository, must be named by a full 40-character commit hash, with its version in a comment on the same line, so a person can see what the hash is: `uses: someone/thing@0123456789abcdef0123456789abcdef01234567 # v2.1.0`;
4. a container image (`docker://...`) must be named by its `sha256` digest.

It reads one line at a time, so a `uses:` split over two lines is not seen. It never looks anything up: it cannot tell whether a hash is the right one, only that the line names a hash and not a tag. Find the hash on the action's own releases page, and check it there.

### How to run it

```
php scripts/check-actions.php
```

Add `--report` to list the same lines but exit with 0, and `--root DIR` to check another folder's `.github`.

**Today it runs with `--report`, in CI and in the local CI scripts**, because the workflows still name one third-party action (`shivammathur/setup-php`) by tag in 11 places. The step lists those lines and passes. Once each of them names a commit hash, take `--report` away in `.github/workflows/ci.yml`, `scripts/ci-local.sh` and `scripts/ci-local.ps1`, and the step fails on any unpinned action from then on.

### What you see

```
.github/workflows/release.yml:113: third-party action is named by a tag or branch, not by a full commit hash "shivammathur/setup-php@v2"
REPORT: 11 lines need a full commit hash (50 "uses:" lines in 4 workflow files, 11 of them third-party). Not counted as a failure, because of --report.
```

Without `--report` the last line starts with `FAIL:`. When everything is pinned it prints `PASS: ...`.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every third-party action is pinned, or `--report` was given. |
| 1 | At least one is not. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no workflow files found. |

## The clock check

`check-clock.php` checks that no product or package code asks the system clock what "today" is. An install has one time zone (Settings › General) and what is stored stays as it is, so at 11 p.m. in Chicago the system clock, which is on UTC, says it is already tomorrow. The one place that knows the install's time zone is the shared clock, [`Anvil\Core\Clock`](../packages/core/src/Clock.php); Keep's own helpers read it (`App\Support\DateOnly::today()`, `App\Support\Month::current()`). Run it after you change PHP or Blade code.

### What it checks

It reads the PHP and Blade files under `app/`, `routes/`, `resources/views/`, `database/migrations/` and, for each package, `packages/NAME/src/`, `routes/` and `resources/views/`. Tests, factories, seeders, build scripts and `vendor/` are not read, and neither is the clock itself (`packages/core/src/Clock.php`). Comments are left out first. A line fails if it has:

1. the helpers `now()` or `today()`;
2. `Carbon::now()`, `CarbonImmutable::now()` or `Date::now()`, or the same with `today()`, `tomorrow()` or `yesterday()`;
3. `date()`, `idate()`, `getdate()`, `localtime()`, `date_create()` or `date_create_immutable()`;
4. `new DateTime()` or `new DateTimeImmutable()` with nothing in it, or with the word `now`, `today`, `tomorrow`, `yesterday` or `midnight`;
5. `::parse('today')` or `::create('today')` (and `now`, `tomorrow`, `yesterday`);
6. `->isToday()`, `->isTomorrow()`, `->isYesterday()`, `->isCurrentMonth()` or `->isCurrentYear()`, which compare with the system clock.

Not flagged: a method of that name on another class (`$this->now()`, `UpdateState::now()`), `time()`, `gmdate()`, and a `DateTime` made from a stored value. Those are moments, and a moment is the same everywhere. It reads one line at a time and does not run the code, so a call it cannot see (a function name held in a variable) is not found; and it does not read JavaScript.

**Keep's copy differs from Anvil Books' in one way: words are not code.** The text of a quoted string is left out, unless the string is only a clock word (`'today'`, so `::parse('today')` is still caught), and in a Blade view only the code is read: `{{ }}`, `{!! !!}`, `@php ... @endphp` and the `( )` of a directive. So a sentence such as "on or before its opening date (Sep 30)" is not taken for `date()`. Books' copy reads those words as code; it would flag three of Keep's sentences.

### Allowing one line

A line that only stamps a moment for storage, and never decides "today", asks `Clock::utc()`. Where that does not fit, put a comment with `clock-ok:` and the reason on the line, or on the line above it:

```
// clock-ok: the time a row was written, kept in UTC
'recorded_at' => now(),
```

In a Blade file: `{{-- clock-ok: the reason --}}`. Each allowed line is printed as a `NOTE:`. An allowance with no reason fails, and so does one that allows nothing, so the list cannot outlive its reasons. Today no line in this repository needs one: every stored timestamp asks `Clock::utc()`.

### How to run it

```
php scripts/check-clock.php
```

Add `--root DIR` to check another folder (it needs its own `app/`, `routes/`, `resources/views/` or `packages/`).

### What you see

```
app/Http/Controllers/HomeController.php:48: asks the system clock directly; ask Anvil\Core\Clock "now()"
FAIL: 1 direct clock call or allowance problem in 472 files checked. Ask Anvil\Core\Clock instead (see scripts/README.md).
```

When it is clean it prints `PASS: N files checked; no direct clock call outside Anvil\Core\Clock (M allowed with a reason).`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | No direct clock call. |
| 1 | At least one, or a problem with an allowance. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no code found to check. |

## The quantities check

`check-quantities.php` checks that no Keep code does arithmetic on a quantity or a price in SQL. Quantities of securities and coins (up to 18 decimal places) and prices (up to 12) are stored as text in plain decimal form, because SQLite has no exact decimal column. A database that adds, averages, compares or sorts them works on text or on floating-point numbers: "10" sorts before "9", and 0.1 + 0.2 is not 0.3. Their arithmetic is exact decimals in PHP, `App\Money\Quantity` and `App\Money\Price`. Run it after you change PHP or Blade code. It is Keep's own; Anvil Books has no quantities.

### What it checks

It reads the PHP and Blade files under `app/`, `routes/`, `resources/views/` and `database/`. The columns are `quantity`, `quantity_original`, `quantity_open`, `other_quantity`, `fee_quantity` and `price`. Comments are left out first; quoted strings are kept, because a column's name is a string. A line fails if it has:

1. `->sum()`, `->avg()`, `->average()`, `->min()`, `->max()`, `->increment()` or `->decrement()` of one of those columns (in SQL, and on a collection too, where PHP would add them as floating-point numbers);
2. `->orderBy()`, `->orderByDesc()`, `->latest()`, `->oldest()` or `->reorder()` by one of them;
3. `->where()`, `->orWhere()`, `->having()` or `->orHaving()` comparing one of them with `<`, `>`, `<=` or `>=`, or `->whereBetween()` and the like on one;
4. raw SQL (`DB::raw()`, `->selectRaw()`, `->whereRaw()`, `->havingRaw()`, `->orderByRaw()`, `->groupByRaw()`, `DB::select()`, `DB::statement()` and the like) that names one of them;
5. a quoted string with `SUM(`, `AVG(`, `MIN(`, `MAX(`, `TOTAL(` or `CAST(` and one of them in it.

Reading and writing the text, and asking whether it equals a value, are fine. It reads one line at a time and does not run the code, so a column name held in a variable is not found.

### Allowing one line

Put a comment with `quantity-ok:` and the reason on the line, or on the line above it. Each allowed line is printed as a `NOTE:`; an allowance with no reason, or one that allows nothing, fails. Today no line needs one.

### How to run it

```
php scripts/check-quantities.php
```

Add `--root DIR` to check another folder.

### What you see

```
app/Invest/Holdings.php:31: adds up or changes a quantity or price with ->sum()
FAIL: 1 line with SQL arithmetic on a quantity or price, or an allowance problem, in 365 files checked. Work with App\Money\Quantity and App\Money\Price in PHP instead (see scripts/README.md).
```

When it is clean it prints `PASS: N files checked; no SQL arithmetic on a quantity or price (M allowed with a reason).`

### Exit codes

| Code | Meaning |
|---|---|
| 0 | No SQL arithmetic on a quantity or price. |
| 1 | At least one, or a problem with an allowance. |
| 2 | Setup or usage error: unknown option, the folder cannot be found, or no code found to check. |

## The docs check

`check-docs.php` checks that the docs say what is true today, for a reader who was not there while the project was built. Run it after you change any Markdown file or workflow. CI and the local CI scripts run it. It is Anvil Books' script, unchanged: everything product-specific comes from `product.json`.

From the repository root:

```
php scripts/check-docs.php
php scripts/check-docs.php --public-release
```

It reads the Markdown files and the files under `.github/` for:

- **stale statements**: phrases that were true once and are not any more. The list is `STALE_PHRASES` at the top of the script:

  ```
  not yet on GitHub
  Pre-release 0.1
  not run yet
  has not run
  planned; not built or tested
  ```

  Say instead what is true now: what has been tried, and where, or what is still to try.
- **build-diary words**: the codes of decisions in the project's plans, and commits named by their hash. These fail:

  ```
  plan decision, plan decisions, plan scope
  plan R8             the word "plan" and a code (one or two capital letters and a number)
  (P5), (P1 to P10)   such codes alone in brackets
  commit 380773c      the word "commit" and a hash
  ```

  Say what is true now. The history of how it was built belongs in `CHANGELOG.md`, which is not checked.

It reads every text file (not `vendor/`, `node_modules/`, `storage/`, `tests/`, the lock files or the third-party license texts) for:

- **the source address**: `github.com/OWNER`, as `product.json`'s `source.url` names it, may be written in `product.json` only. Pages read it from there (Settings › About does).
- **the contact address**: `product.json`'s `contact.email` is the project's contact address, which `CODE_OF_CONDUCT.md` gives and `SECURITY.md` points to. Until the first public release it is a placeholder, written the same way in those three files. Without `--public-release` the placeholder is a `NOTE:` line and passes. With `--public-release` the check fails while `contact.email` is missing, is not an email address or is still the placeholder, while the placeholder is left in any file, or while `CODE_OF_CONDUCT.md` does not give the address. The release workflow runs it that way for a public release. To set the address: put it in `contact.email`, and in place of the placeholder in `CODE_OF_CONDUCT.md` and `SECURITY.md`.

Fenced code blocks in Markdown are skipped for the first two checks. Output: one line per problem (`file:line: ...`), `NOTE:` lines, then `PASS: ...` or `FAIL: ...`. Exit codes: 0 no problem, 1 at least one, 2 a setup or usage error.

## The sign-off check

`check-signoff.php` checks that every commit of a pull request has a `Signed-off-by:` line, which [CONTRIBUTING.md](../CONTRIBUTING.md#sign-off-your-commits-dco) asks for (the Developer Certificate of Origin). CI runs it on pull requests, with the pull request's base and head commits. It is Anvil Books' script, unchanged. To run it yourself before you open one:

```
php scripts/check-signoff.php origin/main HEAD
```

It reads each commit after the first one up to and including the second (`git log BASE..HEAD`), leaving out merge commits. A commit passes when one of its lines starts with `Signed-off-by:` and holds a name and an address in angle brackets, as `git commit -s` writes it. The line is not compared with the commit's author. For each commit that fails it prints its hash and subject, then how to add the line (`git commit --amend -s --no-edit` for the last commit, `git rebase --signoff <the branch you started from>` for several) and `FAIL: ...`. Exit codes: 0 every commit signed off (or none to check), 1 at least one is not, 2 a setup or usage error (not two commits, or a name git does not know).

## The release scripts

`scripts/bill-of-materials.php` and `scripts/sign-release.php` belong to the release process ([docs/release-process.md](../docs/release-process.md)). They are Anvil Books' scripts, unchanged: the names come from `product.json`. Neither needs a dependency of its own.

- **`php scripts/bill-of-materials.php sbom --version VERSION [...]`** writes the software bill of materials, CycloneDX 1.6 JSON: the application, every PHP package in `composer.lock`'s `packages` (what a build without development packages ships; the platform's own `packages/*` marked first-party), every npm package in `package-lock.json` that is not marked dev, optional or devOptional (the fonts among them), and, when given, the FrankenPHP release with its assets' checksums (`--frankenphp TAG --asset NAME=SHA256`). The same lock files and options give the same file (`--timestamp` or `SOURCE_DATE_EPOCH` fixes the time). **`notices`** writes the third-party notices from the same list, with the license texts the installed packages carry (`vendor/`, `node_modules/`) and FrankenPHP's. With `--frankenphp TAG`, both also take in what is built into that FrankenPHP (PHP, Caddy, Go's runtime and the Linux program's libraries and PHP extensions) from the license texts gathered for that version in `packages/platform/desktop/notices/frankenphp-TAG` (see [its README](../packages/platform/desktop/notices/README.md)). A version without that folder is refused, so a release's notices are never incomplete without saying so. **`check-notices`** is CI's check of that folder: the FrankenPHP version the workflows pin (`PINNED_VERSION`, the same in `release.yml`, `desktop-trial.yml` and `desktop-package.yml`) has its folder, and every text its `sources.json` lists is there with the SHA-256 it records. `--out FILE` writes to a file. Exit codes: 0 written (or checked), 1 a file is missing or wrong, 2 usage.
- **`php scripts/sign-release.php sign FOLDER SECRET_KEY_FILE [--also-trust PUBLIC_KEY_FILE]`** signs a downloaded release with the release key, offline: it checks every file against `SHA256SUMS`, opens each update package as the updater does (signed by the run's throwaway key in `ci-public-key.txt`, `--ci-key` for another file), prints every key in the package's own list of trusted keys (lines that start with `KEY:`), and refuses the package unless that list is exactly the expected keys: the key being used, and each key named with `--also-trust PUBLIC_KEY_FILE` (the backup key). A list that lacks one of them, holds any other key, or has a line that is not a key is refused; then it writes each package again signed with the release key, rewrites `SHA256SUMS` and signs it (`SHA256SUMS.sig`), and writes `release-public-key.txt`. Nothing changes until every check has passed. **`verify FOLDER PUBLIC_KEY_FILE`** checks the signature, every checksum and every package. Exit codes: 0 done, 1 refused (the reason is printed after `REFUSED:`), 2 usage. It has only been run with throwaway keys (its tests); no real key exists.

## Local CI scripts

`ci-local.ps1` (Windows PowerShell) and `ci-local.sh` (bash) are two copies of the same script. They run, on your own computer, the checks that the continuous-integration workflow in `.github/workflows/ci.yml` runs, one after another. Run one before you ask for a commit. A green result here is a good sign, not a green run on GitHub.

### How to run it

From anywhere inside the repository:

- **Windows:** `powershell -NoProfile -File scripts\ci-local.ps1`
  (If PowerShell refuses to run the file because of its execution policy, add `-ExecutionPolicy Bypass` to that one command.)
- **Linux, macOS, or Git Bash on Windows:** `bash scripts/ci-local.sh`

You need `php` (8.3 or newer), `composer`, `npm` and `git` on your PATH, and the project's packages installed (`composer install` and `npm install`). If a tool is missing, the script says which and stops with exit code 2. Composer and npm must be able to reach their package registries for the last step. Nothing is installed. The front-end build writes `public/build/`, which git ignores, and the schema step uses a temporary SQLite file that is removed afterwards.

### The steps

It stops at the first step that fails.

| # | Step | What it runs |
|---|---|---|
| 1 | composer validate --strict | `composer validate --strict` |
| 2 | shared packages (sync-shared --check) | `scripts/sync-shared.sh --check` (`sync-shared.ps1 -Check` in PowerShell), described above |
| 3 | PHP syntax (php -l) | `php -l` on every `.php` file under `app/`, `packages/`, `config/`, `routes/`, `database/` and `tests/` |
| 4 | code style (pint --test) | `vendor/bin/pint --test` |
| 5 | compiled views (view:cache, view:clear) | `php artisan view:cache`, then `php artisan view:clear` |
| 6 | tests on SQLite | `php artisan test` with `ANVIL_TEST_DB=sqlite` and the other database settings cleared, whatever is set in your shell |
| 7 | tests on MySQL | the same on MySQL, only if configured (below); otherwise skipped |
| 8 | tests on MariaDB | the same on MariaDB, only if configured (below); otherwise skipped |
| 9 | schema fingerprint (fresh SQLite migrate, --check) | `php artisan migrate --force` on a new temporary SQLite file, then `php artisan anvil:schema:fingerprint --check` |
| 10 | front-end build (npm run build) | `npm run build` |
| 11 | palette contrast and the accent ramp | `php artisan anvil:contrast` (every theme's contrast pairs, and each accent kept apart from its theme's danger, warning and success colors) and `php artisan anvil:ramp --check` |
| 12 | Markdown links, notices, workflow actions, the clock and the docs | `php scripts/check-links.php`, `php scripts/bill-of-materials.php check-notices` ([the release scripts](#the-release-scripts)), `php scripts/check-actions.php --report` (report only for now: see [the workflow actions check](#the-workflow-actions-check)), `php scripts/check-clock.php` ([the clock check](#the-clock-check)), `php scripts/check-quantities.php` ([the quantities check](#the-quantities-check)) and `php scripts/check-docs.php` ([the docs check](#the-docs-check)) |
| 13 | forbidden-content scan | the scan described above, with `-RequireDenylist` (`--require-denylist` in bash) only if the denylist file exists; otherwise it runs without that flag and prints a `NOTE:` line |
| 14 | dependency audits (composer audit, npm audit) | `composer audit` and `npm audit --audit-level=high` |

### The MySQL and MariaDB legs

Set these environment variables to run steps 7 and 8. Without the three required ones, the step prints a `SKIP:` line and the run carries on. A skipped step is not a pass: it means that engine was not checked.

| MySQL | MariaDB | Meaning |
|---|---|---|
| `ANVIL_CI_MYSQL_HOST` | `ANVIL_CI_MARIADB_HOST` | Required: the server's host name or address |
| `ANVIL_CI_MYSQL_DATABASE` | `ANVIL_CI_MARIADB_DATABASE` | Required: a database used only for CI |
| `ANVIL_CI_MYSQL_USERNAME` | `ANVIL_CI_MARIADB_USERNAME` | Required: the user name |
| `ANVIL_CI_MYSQL_PORT` | `ANVIL_CI_MARIADB_PORT` | Optional: the port |
| `ANVIL_CI_MYSQL_PASSWORD` | `ANVIL_CI_MARIADB_PASSWORD` | Optional: the password |

The script copies them onto `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PORT` and `DB_PASSWORD`, and sets `ANVIL_TEST_DB` to `mysql` or `mariadb`, for that one run. These are the settings `tests/bootstrap.php` reads. The script also clears `DB_SOCKET` and `DB_URL`, so nothing else in your shell changes where the tests connect. It never prints a value, and there is no secret in either script.

Use a database that exists only for CI and holds nothing you want to keep: the tests that need Keep's tables run `migrate:fresh` before each test, which empties every table in it (see [docs/databases.md](../docs/databases.md)).

### How the GitHub workflow differs

`.github/workflows/ci.yml` runs the same checks in its `checks` job on PHP 8.4 (every step but 7 and 8), the other test legs in a `tests` job (PHP 8.3 on SQLite, MySQL 8.0 and MariaDB 11.8, and PHP 8.4 on MySQL and MariaDB, with the two database servers as throwaway service containers), the browser test in a third job (see [The browser test](#the-browser-test)), and on pull requests the sign-off check ([the sign-off check](#the-sign-off-check)). What runs when:

| When | What runs |
|---|---|
| A push to `main` | The `checks` job only: every check, and the tests on SQLite with PHP 8.4. A push to any other branch runs nothing. |
| A pull request | Everything, once: the checks, the five other test legs, the browser test's sample and the sign-off check. Only the `pull_request` event runs it, so a branch with a pull request is not run twice. |
| By hand (Actions › CI › Run workflow) | The checks, the five other test legs and the browser test's sample; with **Also run the whole browser matrix** ticked (`whole_browser_matrix`), the whole matrix in ten parallel parts instead. |
| Nightly (06:17 UTC) | The checks and the five other test legs, but only when `main` has a commit from the last 24 hours. No browser test. |
| Before a release | Everything, with the whole matrix in its ten parts: the release workflow calls CI with `whole_browser_matrix: true` and builds nothing unless it passes. |

A newer run of the same kind for the same branch or pull request cancels the one still running. The browser sample's time limit is 120 minutes (75 until December 23, 2026). The whole matrix runs as ten jobs (`browser-whole`, `--shard=1/10` to `10/10`; four until December 23, 2026), 120 minutes each, and `browser-whole-result` then checks with `tests/browser/shards.cjs` that the ten reports are there, add up to every cell once, and have no findings (in one job, on November 17, 2026, the whole matrix ran out its 120 minutes unfinished; [the release process](../docs/release-process.md#what-ci-runs-and-what-it-costs) has the timings). Each browser job keeps the server's logs as an artifact when something failed (see [When the server fails](#when-the-server-fails)). The private denylist is not available on GitHub, so the scan there checks file names and secret patterns only. That is why the full scan, with the denylist, is something to run here before every push.

Other workflows: `.github/workflows/desktop-trial.yml` and `desktop-package.yml` are Keep's copies of Anvil Books' desktop trial (less its Docker job: Keep has no container image) and portable-package workflows; both run only when started by hand from the Actions tab. The desktop trial's folder, embedded and Windows jobs passed on GitHub for Keep (October 26 and 27, 2026); its install trials (the tarball, the AUR package and the installer) have not been started for Keep. `.github/workflows/release.yml` builds a release and publishes nothing (see [docs/release-process.md](../docs/release-process.md)). `.github/dependabot.yml` opens at most one grouped pull request a month for each of Composer, npm and the GitHub Actions the workflows use.

### What you see

One line per step, then a summary:

```
PASS: composer validate --strict
PASS: shared packages (sync-shared --check)
PASS: PHP syntax (php -l)
...
SKIP: MySQL leg (set ANVIL_CI_MYSQL_HOST, ANVIL_CI_MYSQL_DATABASE, ANVIL_CI_MYSQL_USERNAME)
...
Summary: 12 passed, 0 failed, 2 skipped, 0 not run (14 steps).
Result: PASS
```

A failing step prints `FAIL:` with its name, then the last 60 lines of that step's output, then the summary and `Result: FAIL (stopped at: ...)`. A passing step prints only its `PASS:` line.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every step passed or was skipped. |
| 1 | A step failed. |
| 2 | A required tool (`php`, `composer`, `npm` or `git`) is not on PATH. |

## The browser test

`tests/browser/accessibility.cjs` (`npm run test:browser`) is Keep's standing browser test, adopted from Anvil Books' (`tests/browser` at Books `5b156ba`, brought up to Books `f5d4234`; the shared code it tests is now at Books `fbedc9a`). It is not one of the scripts in this folder, but **the whole matrix is run locally before each commit that touches a screen**, and before a release. CI runs it too: the sample on pull requests and when started by hand (the `browser` job); the whole matrix, in four parallel parts, only when started by hand with the `whole_browser_matrix` box ticked and before a release (`browser-whole` and `browser-whole-result`). Not on a push, and not nightly.

### What it does

It serves a throwaway install from this working tree (PHP's built-in server, SQLite, a new data folder under the system's temporary folder that is removed afterwards; never the desktop app's own folder), walks the setup wizard, signs in, opens every empty state, loads the sample household from Home's first run, and opens every screen with it: Home, Spending and its tabs, a split transaction and its rebalance step, Rules, Subscriptions, the budget (a month, setup, a category, envelope mode), the bill calendar and its list, What repeats, Settings, and the error pages. On each page, in each theme, light and dark, at each width, it runs axe-core's WCAG 2.0, 2.1 and 2.2 A and AA rules, tabs through every control for a visible focus indicator at 3:1, checks what axe cannot (errors tied to their fields, error summaries that link to them, the skip link and landmarks, targets of at least 24 px), and checks that nothing is cut or scrolls sideways and that there are no console, script, CSP or network errors. Once per page it also turns on forced colors (a Windows contrast theme) and checks the focus outline and the marks.

Once in each run it also does what a person does with a few pages (`tests/browser/behaviours.cjs`), with the page script and in a second browser context without it: ticks transactions, checks that the bar comes, counts, applies and goes, that the rows stay where they are and that nothing with the focus is under the bar; follows the debt schedule's link to its folded table and opens the folds; and looks at five lists at 768 and 390 px, where each row's main amount stands at the top right beside its name with its column's name under it, and at a ticked row, which keeps its tint under the pointer. What isn't so is a `behaviour` finding.

### How to run it

It needs the front-end build (`npm run build`), PHP with `pdo_sqlite` (set `ANVIL_PHP` to its path if `php` is not on the PATH), the development packages (`npm install`: `playwright` 1.64.0, `playwright-core` 1.64.0 and `@axe-core/playwright` 4.13.0) and the installed Chrome. Nothing is downloaded.

- `npm run test:browser` runs the whole matrix: sixteen themes (the twelve, High contrast, Terminal and Hearth in dark only, and Custom), light and dark, at 320, 390, 768 and 1280 px.
- `npm run test:browser -- --sample` runs Harbor, Glacier, High contrast and Custom, light and dark, at 320 and 1280 px.
- `npm run test:browser -- --shard=2/4` runs one part of the whole matrix: the 120 cells in order, cut into 4 runs of 30. The four parts together are the whole, each cell once, and only the first part has the forced-colors check's cell (the first theme, light, 1280 px). `node tests/browser/shards.cjs <folder> --of=4` reads the parts' reports under `<folder>` and passes only when all four are there, no cell was run twice, together they are every cell, and none has findings; CI runs the whole matrix as ten jobs this way (`--shard=1/10` to `10/10`, `--of=10`).
- `--pages=budget,bills`, `--themes=`, `--modes=`, `--widths=`, `--workers=4`, `--port=48190` (the first server's port; it refuses a port something else holds), `--out=<folder>`, `--logs=<folder>` (where the server's logs go when something fails; below), `--report-only` and `--keep` narrow or keep a run; see the top of the file.

### What you see

A summary by rule and by page, and the path of the full report (`browser-report.txt` and `.json`), which lists every finding with the element, where it shows and why. It exits 0 when there are no findings, 1 when there are, and 2 when the test itself could not run.

### When the server fails

A page that answers 500 or more (but maintenance mode's 503, which the run asks for) is a `server-error` finding, and so is a PHP server that stops by itself. Each one is printed at once, so it can be read in a GitHub Actions log (where it is also an error annotation): the time, the method, the address, the status, the worker and its server's port, the run's part and the page state; then, for the first five, what the app's log (`storage/logs` in the throwaway install) gained since the last excerpt, up to 60 lines (the error and its stack trace), and the last 12 lines of that server's own output that are not a connection or a file served. Later ones get one line each, up to 50. The test's environment logs every exception the app reports, with its stack trace, to `storage/logs/laravel.log` in the install (`LOG_CHANNEL=single`, `LOG_LEVEL=warning`); the app's own defaults are not changed.

When there was a server error, or the run failed, could not start a server, or was interrupted (Ctrl+C, or the CI runner stopping the job), the install's logs are copied out **before its data folder is removed**: every file under `storage/logs`, each server's output (`server-<n>.log`), `what-happened.txt` (the events and the files) and `events.json`, into `--logs=<folder>` (by default `server-logs` in the report folder). A clean run copies nothing.

Neither PHP's server nor Laravel writes a request's body or its cookies to those files, and the runs use the made-up sample household only. Even so, everything printed and copied is redacted (`tests/browser/server-logs.cjs` lists the rules): the Cookie, Set-Cookie and Authorization headers; the value of anything whose name holds session, token, password, passphrase, secret, signature, remember, app_key or api_key; password hashes; the app's encrypted values; `base64:` keys; and every run of 40 or more letters and digits in mixed case (session ids, remember tokens). An SQL statement in an error keeps its other values, because they are what explains it.

`node tests/browser/server-logs-check.cjs` checks all this (CI runs it before the sample): it sets up a throwaway install in Chrome with the same watcher, overwrites that install's database file from outside the app so the next page is a real 500 (nothing is added to the app for it), stops the server as a crash would, and passes only when both are noted and printed with the error and its stack trace, the copies are there after the data folder is gone, and no session id or password hash of the install is in them. It exits 0 when it passes, 1 when a check fails (the copies are kept, and their folder named), and 2 when it could not run; `--port=` (48490 by default) moves its one server, and `--keep` keeps the copies after a pass.

### Screenshots

`node tests/browser/shots.cjs --out=<folder>` makes the same kind of throwaway install, loads the sample household, and saves full-page screenshots of Keep's 0.2 screens (Home, the budget, envelope mode, the bill calendar, What repeats, Subscriptions, Rules, a split transaction) at 1280 and 390 px; `--widths=`, `--theme=`, `--mode=` and `--pages=` change what it takes. It is for a look by eye; it checks nothing. The README's framed screenshots in `docs/images/` are not made by it: they are taken by hand from the same kind of throwaway install (the sample household plus the browser helper's `reconcile`, `investments`, `plan-debt all` and, for Taxes, `taxes`), in Glacier, light and dark, and framed; the CHANGELOG says how each set was made.

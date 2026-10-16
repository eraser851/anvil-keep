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

Skipped: web addresses (`https:`, `mailto:` and other schemes), code blocks, code spans and HTML comments. It reads one line at a time, so a link split across two lines is not seen. Anchors in files that are not Markdown (for example a line number in a PHP file) are not checked.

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

## Local CI scripts

`ci-local.ps1` (Windows PowerShell) and `ci-local.sh` (bash) are two copies of the same script. They run, on your own computer, the checks that the continuous-integration workflow in `.github/workflows/ci.yml` runs after a push, one after another. Run one before you ask for a commit. The workflow has not run on GitHub yet, so a green result here says nothing about GitHub; a green run there can be confirmed only after the first push.

### How to run it

From anywhere inside the repository:

- **Windows:** `powershell -NoProfile -File scripts\ci-local.ps1`
  (If PowerShell refuses to run the file because of its execution policy, add `-ExecutionPolicy Bypass` to that one command.)
- **Linux, macOS, or Git Bash on Windows:** `bash scripts/ci-local.sh`

You need `php` (8.3 or newer), `composer`, `npm` and `git` on your PATH, and the project's packages installed (`composer install` and `npm install`). If a tool is missing, the script says which and stops with exit code 2. Composer and npm must be able to reach their package registries for the last step. Nothing is installed. The front-end build writes `public/build/`, which git ignores.

### The steps

It stops at the first step that fails.

| # | Step | What it runs |
|---|---|---|
| 1 | composer validate --strict | `composer validate --strict` |
| 2 | PHP syntax (php -l) | `php -l` on every `.php` file under `app/`, `packages/`, `config/`, `routes/`, `database/` and `tests/` |
| 3 | code style (pint --test) | `vendor/bin/pint --test` |
| 4 | compiled views (view:cache, view:clear) | `php artisan view:cache`, then `php artisan view:clear` |
| 5 | tests on SQLite | `php artisan test` with `ANVIL_TEST_DB=sqlite` and the other database settings cleared, whatever is set in your shell |
| 6 | tests on MySQL | the same on MySQL, only if configured (below); otherwise skipped |
| 7 | tests on MariaDB | the same on MariaDB, only if configured (below); otherwise skipped |
| 8 | front-end build (npm run build) | `npm run build` |
| 9 | Markdown links | `php scripts/check-links.php` |
| 10 | forbidden-content scan | the scan described above, with `-RequireDenylist` (`--require-denylist` in bash) only if the denylist file exists; otherwise it runs without that flag and prints a `NOTE:` line |
| 11 | dependency audits (composer audit, npm audit) | `composer audit` and `npm audit --audit-level=high` |

### The MySQL and MariaDB legs

Set these environment variables to run steps 6 and 7. Without the three required ones, the step prints a `SKIP:` line and the run carries on. A skipped step is not a pass: it means that engine was not checked.

| MySQL | MariaDB | Meaning |
|---|---|---|
| `ANVIL_CI_MYSQL_HOST` | `ANVIL_CI_MARIADB_HOST` | Required: the server's host name or address |
| `ANVIL_CI_MYSQL_DATABASE` | `ANVIL_CI_MARIADB_DATABASE` | Required: a database used only for CI |
| `ANVIL_CI_MYSQL_USERNAME` | `ANVIL_CI_MARIADB_USERNAME` | Required: the user name |
| `ANVIL_CI_MYSQL_PORT` | `ANVIL_CI_MARIADB_PORT` | Optional: the port |
| `ANVIL_CI_MYSQL_PASSWORD` | `ANVIL_CI_MARIADB_PASSWORD` | Optional: the password |

The script copies them onto `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PORT` and `DB_PASSWORD`, and sets `ANVIL_TEST_DB` to `mysql` or `mariadb`, for that one run. These are the settings `tests/bootstrap.php` reads. The script also clears `DB_SOCKET` and `DB_URL`, so nothing else in your shell changes where the tests connect. It never prints a value, and there is no secret in either script.

Use a database that exists only for CI and holds nothing you want to keep, because later tests are expected to create and empty tables in it. None of the current tests use the database, so today these two legs only show that the settings are accepted.

### How the GitHub workflow differs

`.github/workflows/ci.yml` runs the same checks in two jobs. Steps 1 to 5 and 8 to 11 run in the `checks` job on PHP 8.4. Steps 5 to 7 also run in the `tests` job, which runs the suite on PHP 8.3 and 8.4 against SQLite, MySQL 8.0 and MariaDB 11.8, with the two database servers as throwaway service containers. The private denylist is not available on GitHub, so the scan there checks file names and secret patterns only. That is why the full scan, with the denylist, is something to run here before every push.

Two other files belong to the same piece of work. `.github/workflows/release.yml` is a placeholder that only prints the planned release stages; it builds and publishes nothing. `.github/dependabot.yml` asks for monthly update pull requests for Composer, npm and the GitHub Actions the workflows use.

### What you see

One line per step, then a summary:

```
PASS: composer validate --strict
PASS: PHP syntax (php -l)
...
SKIP: MySQL leg (set ANVIL_CI_MYSQL_HOST, ANVIL_CI_MYSQL_DATABASE, ANVIL_CI_MYSQL_USERNAME)
...
Summary: 9 passed, 0 failed, 2 skipped, 0 not run (11 steps).
Result: PASS
```

A failing step prints `FAIL:` with its name, then the last 60 lines of that step's output, then the summary and `Result: FAIL (stopped at: ...)`. A passing step prints only its `PASS:` line.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every step passed or was skipped. |
| 1 | A step failed. |
| 2 | A required tool (`php`, `composer`, `npm` or `git`) is not on PATH. |

# Release process

Status: written for the first public preview. The release workflow is built and **publishes nothing**; for Keep it has built one version on GitHub, `0.4.0-preview.1` (December 14, 2026), which was not published. No version has been released, the repository is private, and **no real signing key exists**. Version numbers start at 0.1.0, follow Semantic Versioning, and everything before 1.0 is pre-release; previews are numbered `MAJOR.MINOR.PATCH-preview.N`, such as `0.5.0-preview.1`, the next version meant to be built (no preview of 0.3 was built). A build writes its version into `RELEASE.json` in its copy of the app; a checkout from the repository has none and knows no version.

**What a release offers: two formats.** The Windows installer and the Linux tarball, with the update packages those two installs take. The other formats the shared desktop build can make (the portable ZIP as an install, the AUR package, the single embedded Linux program and the Omarchy integration) stay in the tree and in the desktop trial, and are **not yet released**: the release workflow does not build them and the install pages do not offer them. Keep has no container image.

This page says how a version of Anvil Keep is built, checked, signed offline and uploaded. The building and the checking can be done today; the signing and the upload wait for the first public release. The workflow and the two scripts are Anvil Books', with Keep's names from `product.json`.

## The checklist

A release is made only when its checklist is complete:

1. the whole CI passes: the tests on SQLite, MySQL 8 and MariaDB 11.8 on PHP 8.3 and 8.4, the whole browser matrix (in CI's four parallel parts), the shared packages against `packages/SHARED.lock`, and the style, forbidden-content, link, docs and clock checks. The release workflow runs it first and builds nothing unless it passes (see [what CI runs](#what-ci-runs-and-what-it-costs)). `php scripts/check-actions.php` (without `--report`) passes too: every third-party action the workflows use is named by a full commit hash, so a moved tag cannot change what the build runs. **Not yet true:** `shivammathur/setup-php` is still named by tag in 11 places, and CI only lists them (see [the workflow actions check](../scripts/README.md#the-workflow-actions-check));
2. the desktop trial passes on GitHub, every job: the folder, embedded and Windows jobs, and the install trials (the `tarball`, `aur` and `installer` jobs; the formats that are not yet released are still tried, so they keep working);
3. for a public release, the project contact address is set: `contact.email` in `product.json` and the address in `CODE_OF_CONDUCT.md` and `SECURITY.md`, in place of the placeholder that stands there until then. `php scripts/check-docs.php --public-release` checks it, and the release workflow runs it for a public release (see below);
4. the release workflow builds the version (below), and its artifact checks out;
5. the maintainer approves, and signs (below). Nothing is published without a tag the maintainer creates by hand.

## What a release holds

One run of `.github/workflows/release.yml` builds every file a release holds, and keeps them as one workflow artifact, `anvil-keep-<version>-release`, for 7 days:

| File | What it is |
|---|---|
| `anvil-keep-<version>-windows-x86_64-setup.exe` | The Windows installer: Inno Setup, per user, with no administrator rights. **Not code-signed** until the open-source signing program is set up, which needs the public repository (see [Install on Windows](install/windows.md)). |
| `anvil-keep-<version>-linux-x86_64.tar.gz` | The Linux tarball: the program folder, with `install.sh` and `uninstall.sh` (see [Install on Linux](install/linux.md)). |
| `anvil-keep-<version>-windows-x86_64.zip` | The Windows update package: Settings › Updates installs exactly this file on an install made by the installer. It can also be unpacked and run as a portable folder, but a release does not offer it as a way to install. |
| `anvil-keep-<version>-linux-x86_64.zip` | The Linux update package, for an install made from the tarball. |
| `anvil-keep-<version>-sbom.cdx.json` | The software bill of materials: CycloneDX 1.6 JSON, from the Composer and npm lock files and the FrankenPHP release (with its assets' checksums). Made by `scripts/bill-of-materials.php`, which needs no dependency. |
| `anvil-keep-<version>-THIRD-PARTY-NOTICES.txt` | The third-party notices: every shipped package with its license (the PHP packages, and the npm packages, which include the fonts), the license texts the installed packages carry, FrankenPHP's own license, and the license texts of everything built into FrankenPHP, gathered once per pinned FrankenPHP version in `packages/platform/desktop/notices` (CI checks that the pinned version has its folder). Settings › About shows the main parts and opens this file when the install has it. |
| `SHA256SUMS` | The SHA-256 of every file above. |
| `ci-public-key.txt` | The public half of the run's throwaway signing key, for the signing step only. **Not for publishing.** |

The formats that are not yet released are built elsewhere, for trying only: the portable ZIPs by the Desktop packages workflow (`.github/workflows/desktop-package.yml`), and the AUR package and the embedded program by the desktop trial. None of them is part of a release.

The workflow runs only when someone starts it by hand (Actions → **Release (build only, publishes nothing)** → Run workflow). It first runs the whole CI (`ci.yml`, called by the release workflow), and builds nothing unless it passes. It can only read the repository, uses no secret, creates no release or tag, and uploads to no registry. Its inputs:

- **version**, such as `0.5.0-preview.1`;
- **frankenphp_version**, `v1.13.1` today: the program is fetched and checked as the desktop workflows fetch it (the digest GitHub publishes, the pinned digest, and the provenance FrankenPHP's own release workflows sign);
- **trusted_public_keys**: the public keys the update packages trust (below). Left empty, the packages trust the run's throwaway key only, as the Desktop packages workflow's do: fine for trying a build, never for a release;
- **public_release**: tick it for a public release. The build then stops unless the project contact address is set (`php scripts/check-docs.php --public-release`). A version without a label, such as `1.0.0`, is always treated as public; a preview is not, unless this is ticked.

## Building a release

1. Check the [checklist](#the-checklist)'s first two items.
2. Start the release workflow with the version and, for a real release, the release key's and the backup key's public halves in **trusted_public_keys** (two `anvil-update-public-key:1:...` lines, separated by a space). The packages then trust those two keys and not the throwaway key the run signs them with.
3. When it is green, download the artifact and unpack it into a folder of its own, on the computer that holds the release key.
4. Check it: `sha256sum --check SHA256SUMS` (Linux; on Windows, `Get-FileHash` for each file). Read the run's summary page: the FrankenPHP digests and whether they were pinned, and the throwaway key's id.

## Signing it offline

An offline release key held by the maintainer, with a second, backup key in the trusted list from the first release, as in Anvil Books. No real key exists yet; it is made before the first release, on the maintainer's own computer, and never goes into the repository or CI:

```bash
php packages/platform/desktop/package/make-package.php key release-signing.key release-public.txt
```

Keep the secret file in a password manager or on a hardware token, and the public line where the release workflow can be given it. Make the backup key the same way and keep it somewhere else.

To sign a downloaded release, from a checkout of the same version (after `composer install`):

```bash
php scripts/sign-release.php sign <the release folder> <path to release-signing.key> --also-trust <path to the backup key's public file>
```

`--also-trust` names the public key file of one more key the packages are meant to trust: the backup key. Give it once for each such key, and leave it out if there is none.

It changes nothing until every check has passed:

1. every file `SHA256SUMS` lists is there and matches it;
2. each update package opens the way the updater opens it, signed by the run's throwaway key (`ci-public-key.txt`), and its own list of trusted keys is printed, every key in it, on a line that starts with `KEY:`. The list must be exactly the keys you expect: the key you are signing with, and each key you named with `--also-trust`. A package built without your key in **trusted_public_keys** is refused, because an install of it could never take the next release. A package whose list holds any other key is refused too: the list was written by the build, on a computer that is not yours, and whoever holds an extra key could sign an update that every install of this release would accept. Read the printed keys yourself as well, and compare them with the ones you keep;
3. each package is written again, with the same files and the same manifest, signed with your key, and opened again trusting only that key;
4. `SHA256SUMS` is written again with the new checksums and signed: `SHA256SUMS.sig` (an Ed25519 signature, in the same key format as the update packages'), and `release-public-key.txt` gets your key's public half.

Then check the result as anyone could:

```bash
php scripts/sign-release.php verify <the release folder> release-public-key.txt
```

The copies of the program folder inside the tarball and the installer keep the signature the run made. Nothing checks that copy (the updater checks only the package it is given), and `SHA256SUMS.sig` covers those files. The installer is not code-signed: that is the separate open-source signing program, applied for once the repository is public. Until then Windows SmartScreen warns the first time the installer runs, and the download page will say so.

## Uploading it (at the first public release)

Not done yet, and not automated. Once the repository is public:

1. The maintainer creates the tag (`v<version>`) by hand and a GitHub Release for it.
2. They upload, by hand, every file of the signed folder except `ci-public-key.txt`: the installer, the tarball, the two update packages, the bill of materials, the notices, `SHA256SUMS`, `SHA256SUMS.sig` and `release-public-key.txt`. The public key is also published in the repository and the docs, so it does not rest on the release page alone.
3. The changelog's "Unreleased" section becomes the version's.

## What has been checked

- The scripts on their own: the bill of materials and the signing (`tests/Feature/Release`, with throwaway keys made in a temporary folder), and the shape of the workflows (`WorkflowShapeTest`).
- **On GitHub, for Keep:** the Desktop packages workflow built Keep's portable packages, and the desktop trial's folder, embedded and Windows jobs passed (October 26 and 27, 2026). The same release workflow, in Anvil Books, built its installer, tarball, update packages, bill of materials and notices on GitHub when it still built every format (October 27, 2026).
- **On GitHub, for Keep, December 14, 2026:** the release workflow built `0.4.0-preview.1` from the branch `release/0.4`: its CI passed every test leg and the whole browser matrix in four parts (44 to 66 minutes a part), then the installer, the tarball, the update packages, the bill of materials, the notices and the checksums were built and kept as the run's artifact. Nothing was published or tagged.
- **Not done yet:** Keep's install trials (tarball, AUR package, installer), a signing with a real key (none exists), and the first public release.

### For `0.4.0-preview.1`

Built by the release workflow on December 14, 2026 (above), and not published. The checklist above was **not complete** for it. What was checked before that, and what was not, on `main` at `273c7ea` (0.4 built, before its docs):

- **Checked on a developer's computer (Windows, SQLite, PHP 8.4), December 8, 2026:** `scripts/ci-local.ps1` whole (12 steps passed; the MySQL and MariaDB steps skipped, with no server set); the suite on SQLite, 621 tests and 26,416 assertions; the shared packages against the lock (336 files at Books `fbedc9a`); the strict forbidden-content scan with the private denylist (975 files); `composer audit` and `npm audit`, none; the 0.4 figures against their independent scripts; and the whole browser matrix in four parts, 12,584 renders (143 page states × 88 cells), no findings.
- **Not checked:** the suite on MySQL 8 and MariaDB 11.8 (no database server was allowed on that computer; the 0.4 tables use only the portable schema builder, which is an argument, not a run); CI on GitHub, Keep's desktop trial and the release workflow (GitHub Actions was unavailable to the project from November 18 to December 8, 2026); Anvil Books' own suite, not run again for this version; `php scripts/check-actions.php` without `--report` (11 lines still name an action by tag); a real print. Items 1 and 2 of the checklist wait for these.
- The docs written for 0.4 afterwards were checked again with the suite, the docs, link and notices checks, the shared-packages check and the strict scan; the figures are in the changelog.

### For `0.5.0-preview.1`

Not built. The checklist above is **not complete** for this version. What was checked, and what was not, on `main` at `4ab0731` (0.5 built through its gates) with the docs and the "How Keep works out gains" page of its last step:

- **Checked on a developer's computer (Windows, SQLite, PHP 8.4), December 14, 2026:** `scripts/ci-local.ps1` whole (12 steps passed; the MySQL and MariaDB steps skipped, with no server set); the suite on SQLite, 814 tests and 40,952 assertions; `php artisan keep:lots:verify` on the fixture, after an export is imported and after a backup is restored (in the suite); the shared packages against the lock (336 files at Books `fbedc9a`); the strict forbidden-content scan with the private denylist (1,118 files); `composer audit` and `npm audit`, none; the docs and link checks; and the whole browser matrix in four parts with 0.5's pages before this step (18,216 renders, 207 page states × 88 cells, no findings), then the states of Gains, the new "How Keep works out gains" and a holding's page again in all 88 cells (5,720 renders, no findings).
- **Not checked:** the suite on MySQL 8 and MariaDB 11.8 and on PHP 8.3 (CI's test legs, which run on a pull request, by hand, nightly when `main` changed, and in a release, not on a push); the browser test on GitHub with 0.5's pages (neither the sample nor the whole matrix has run there with them); Keep's desktop trial (its backup and restore drill does not run `keep:lots:verify`); Anvil Books' own suite; `php scripts/check-actions.php` without `--report`; a real print. Items 1 and 2 of the checklist wait for these.

## What CI runs, and what it costs

GitHub counts Actions minutes for each job, rounded up to the whole minute. The workflow `.github/workflows/ci.yml` is shaped so that an ordinary push costs one job:

| When | What runs |
|---|---|
| A push to `main` | The checks job only. It runs the tests on SQLite with PHP 8.4, and every check. A push to any other branch runs nothing. |
| A pull request | Everything, once: the checks, the other five test legs (PHP 8.3 on SQLite, MySQL and MariaDB; PHP 8.4 on MySQL and MariaDB), the browser test's sample, and the sign-off check. Only the `pull_request` event runs it, so a branch with a pull request is not run twice. |
| By hand (Actions › CI › Run workflow) | The checks, the five other test legs and the browser test's sample. With the box **Also run the whole browser matrix** ticked (the `whole_browser_matrix` input), the whole matrix in ten parallel parts instead of the sample. |
| Nightly (06:17 UTC) | The checks and the five other test legs (SQLite, MySQL and MariaDB on PHP 8.3 and 8.4), but only when `main` has a commit from the last 24 hours; otherwise one small job finds that out and nothing else runs. **No browser test.** |
| Before a release | Everything, with the whole browser matrix in its ten parts: the release workflow calls CI with `whole_browser_matrix: true` and builds nothing unless it passes. |

**The whole browser matrix is run locally** (`npm run test:browser`; on December 14, 2026, as four parts side by side, `--shard=1/4` to `4/4` with 4 workers each, about 36 minutes a part on a developer's computer, 23 to 24 with 0.4's pages) **before each commit that touches a screen.** GitHub runs it only when asked for and before a release. Until November 18, 2026 the nightly run started it whenever `main` had changed: on November 17 it ran out its 120 minutes on GitHub unfinished, and those minutes used up the account's allowance.

**The whole matrix on GitHub, in parts (four until December 23, 2026; ten since).** It is 18,304 renders (208 page states in 88 theme, mode and width cells, December 14, 2026; 12,584 renders and 143 states with 0.4's pages, 8,184 and 93 before them). GitHub's 2-core runner did the pull-request sample (then 1,488 renders) in 20.8 minutes on November 16, 2026, about 72 renders a minute with 4 workers, and the sample of 2,144 renders (134 states) in 43.6 minutes on December 8, 2026, about 49 a minute. On December 14, 2026, in the release run of `0.4.0-preview.1`, it did the whole matrix with 0.4's pages (3,146 renders a part) in 44, 46, 62 and 67 minutes, the slowest part about 47 renders a minute. CI runs it as four jobs side by side (`npm run test:browser -- --shard=1/4` to `4/4`), each 22 consecutive cells, now 4,576 renders: by those parts' times, about 64 to 97 minutes each, which would pass the old limit of 90, so the limit is 120 (60 until December 8, 2026, then 90 until 0.5's pages). The sample is now 3,328 renders (208 states in 16 cells), about 68 minutes at 49 a minute, under its limit of 75 (45 until December 8, 2026). Neither has been timed on GitHub with 0.5's pages. **Since December 23, 2026 it is larger than that:** with 0.6's pages and the four new themes it is 32,520 renders (271 page states in 120 cells), 8,130 a part, which at 47 to 49 renders a minute is about 170 minutes, past the limit of 120; so on that day it was split into ten parts (`--shard=1/10` to `10/10`, 12 cells each; eight for a few hours first). With 0.7's People pages it is 38,520 renders (321 page states), 3,852 a part: 32 minutes at the fastest rate on record (122 renders a minute, the sample of December 22, 2026) and 82 at the slowest (47), inside the limit of 120 with room for more pages. The ten parts have not yet run on GitHub. The sample is 5,136 renders (321 states in 16 cells): 42 minutes at the fastest rate and about 105 at 49 a minute, so its limit was raised from 75 to 120 on the same day. One more small job (`tests/browser/shards.cjs`) reads the parts' reports and fails unless every one is there, no cell was run twice, together they are every cell, and none has findings. Splitting does not save minutes (GitHub counts each job's), but it lets the run finish.

**When a browser page fails on the server.** A page that answers 500 or more (but maintenance mode's 503), or a PHP server that stops by itself, is printed in the job's log at once with the app's own log (the error and its stack trace) and the end of the server's output, and is a finding. When that happens, or the run fails or is stopped, the install's logs are copied out, redacted, before its throwaway data folder is removed, and kept as an artifact for 7 days: `browser-server-logs` for the sample, `browser-server-logs-whole-<part>-of-10` for a part of the whole matrix. A clean run keeps none. Before the sample, the job runs the self-check of this (`tests/browser/server-logs-check.cjs`, which forces a real 500 on a throwaway install). [The browser test](../scripts/README.md#when-the-server-fails) says what is kept and what is redacted. Not yet seen on GitHub: no run has failed on the server since, so neither upload has been made there.

A newer run of the same kind for the same branch or pull request cancels the one still running. Dependabot opens at most one pull request a month for each kind of dependency (PHP, JavaScript, GitHub Actions), with every update of that kind in it; security updates still come as soon as they are published.

**Minutes per run**, worked out from the jobs' time limits (a job is stopped at its limit, so a run costs at most that), and, for the browser jobs, from the sample's rate on GitHub (above). The sample's limit is 120 minutes (75 until December 23, 2026); each of the ten parts of the whole matrix has 120, and the job that checks the parts 5.

A test leg's limit went from 20 to 40 minutes on December 8, 2026: with 0.4's tests both MySQL 8.0 legs were stopped at 20 minutes with no test failing, and one MariaDB leg took 18. The other legs took 4 to 8 minutes, so a run is expected to cost far less than its limits. In the release run of December 14, 2026 (0.4's tests), the MySQL legs took 27 to 29 minutes, the MariaDB legs 15 and 16, PHP 8.3 on SQLite 4 and the checks 6; 0.5 adds about 30 per cent more tests, so the MySQL legs may come near their 40. They did: in the nightly run of December 15, 2026 (0.5's tests) PHP 8.4 on MySQL took 31 minutes and PHP 8.3 on MySQL was stopped at 40 with no test failing, so the limit is 60 minutes from that day. On December 18, 2026 (0.6's tests) both MySQL legs were stopped at 60 minutes with no test failing, before the vault's and the Taxes pages' tests, while the MariaDB legs took 22 and 29; from that day the MySQL service keeps its data in memory (`--tmpfs`), which is where the time went. Timed on December 22, 2026, in a run started by hand with 992 tests: every leg passed, the MySQL legs in 51 and 54 minutes, the MariaDB legs in 21 and 30, SQLite in 8. That is too near 60 with 60 more tests added the same day, so the limit is 90 minutes from that day. A second run that day with 1,052 tests passed on every leg: the MySQL legs in 43 and 54 minutes, the MariaDB legs in 31 and 53, SQLite in 9; the same leg can take twice as long from one run to the next.

| | Jobs | At most |
|---|---|---|
| Before: a push to `main` | checks (20), six test legs (6 × 20), the whole browser test (120) | 260 minutes |
| Now: a push to `main` | checks (20) | 20 minutes |
| Now: a pull request | checks (20), five test legs (5 × 90), the browser test's sample (120), the sign-off check (5) | 595 minutes |
| Until November 18, 2026: by hand, nightly or before a release | checks (20), five test legs (5 × 20), the whole browser test in one job (120, and it did not finish) | 240 minutes |
| Now: nightly, when `main` changed | checks (20), five test legs (5 × 90) | 470 minutes |
| Now: by hand | checks (20), five test legs (5 × 90), the browser test's sample (120; 21 on record in November, 44 on December 8, 2026, 36 on December 22, 2026, with 0.6's pages) | 590 minutes |
| Now: by hand with the whole matrix, or before a release | checks (20), five test legs (5 × 90), the whole matrix's ten parts (10 × 120; 219 minutes in all on December 14, 2026 with 0.4's pages in four parts; 320 to 820 expected now, by the fastest and slowest rates on record) and the job that checks them (5) | 1,675 minutes by the limits |

See also: [CHANGELOG](../CHANGELOG.md), [upgrading](upgrade.md), [SECURITY](../SECURITY.md), [the desktop build](../packages/platform/desktop/README.md).

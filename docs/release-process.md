# Release process

Status: no version of Anvil Keep has been released. 0.1.0 is a private pre-release (plan decision K12).

- **Version numbers** start at 0.1.0. Everything before 1.0 is pre-release. A build writes its version into `RELEASE.json` in its copy of the app; a checkout from the repository has none and knows no version.
- **The checklist before a release:** the suite passes on SQLite, MySQL 8.0 and MariaDB 11.8 (`.github/workflows/ci.yml`); `scripts/sync-shared.sh --check`, code style, the link check and the forbidden-content scan pass; the desktop trial passes on Windows and Linux (`.github/workflows/desktop-trial.yml`); and the maintainer approves. Nothing is published without a tag the maintainer creates by hand.
- **The portable packages** for Windows and Linux are built by `.github/workflows/desktop-package.yml`, started by hand from the Actions tab. It uses the shared build in `packages/platform/desktop/package`, signs the packages with a **throwaway key** made in the run (so they can update to each other and to nothing else), and uploads them as a workflow artifact that is deleted after 7 days. It publishes nothing. Signing real releases is a decision for the maintainer. **This workflow has not run on GitHub for Keep yet.**
- `.github/workflows/release.yml` is a placeholder that builds and publishes nothing.
- Each release is planned to come with checksums and a software bill of materials, and the Windows program is planned to be code-signed. Because tax forms change every year, each tax year's support will be its own change in the changelog.

See also: [CHANGELOG](../CHANGELOG.md), [upgrading](upgrade.md), [SECURITY](../SECURITY.md).

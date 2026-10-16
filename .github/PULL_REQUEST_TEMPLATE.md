## What changed

<!-- Describe the change in plain words. Link the issue it relates to, if there is one. -->

## Tests

Tick the databases you ran the tests on. Tests must pass on all three before review. If you could not run one, say so and a maintainer will run it.

- [ ] SQLite
- [ ] MySQL 8
- [ ] MariaDB 11.8

## Migration note

- [ ] This change has no migration.
- [ ] This change has a migration. It is written with the schema builder, works on all three databases, and I describe below what it does and whether it can lose data.

<!-- Migration details, if any. -->

## Documentation

- [ ] I updated the pages in `docs/` that this change affects, or none are affected.
- [ ] I added a line to the "Unreleased" section of `CHANGELOG.md`, or this change is not user-visible.
- [ ] If I changed any Markdown file, `php scripts/check-links.php` passes.
- [ ] Anything I wrote about taxes says that Anvil Keep organizes information and prints forms, is not tax advice, and does not e-file.

## Checks

- [ ] `vendor/bin/pint --test` passes.
- [ ] The forbidden-content scan passes (`scripts/scan-forbidden.sh` or `scripts/scan-forbidden.ps1`).
- [ ] AI drafts only: nothing in this change lets AI save a figure, post, send, pay, file or delete.
- [ ] All math is done in code: money and tax figures use exact decimal math, with no floating-point numbers and no figures taken from an AI.
- [ ] Strict Content Security Policy: no inline scripts or styles, and no remote assets.
- [ ] Local-first: the user's data stays on their machine by default.
- [ ] No telemetry or tracking was added.

## Secrets and private data

- [ ] This change contains no secrets, passwords, keys, tokens, `.env` files, real financial data, tax documents, identification numbers or private names. Test and sample data is made up.

## Sign-off

- [ ] Every commit is signed off with `git commit -s` (see `CONTRIBUTING.md` and `DCO`).

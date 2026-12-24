# Anvil Keep documentation

Status: describes 0.1, a pre-release, with 0.2, 0.3, 0.4, 0.5, 0.6 and 0.7 built in the repository and not released. No version has been released; the preview `0.4.0-preview.1` was built on December 14, 2026 and not published, and the next one meant to be built is `0.5.0-preview.1`.

This is the index of the Anvil Keep documentation. Anvil Keep is a free, open-source, local-first personal finance companion. Version 0.1 keeps track of your accounts, imports the statements you download from your bank (OFX, QFX and CSV), sorts transactions into categories, and shows your balances and the month's spending, on the platform it shares with Anvil Books (setup, sign-in, themes, encrypted backups, export and the desktop app). Each page says plainly what is built, what has only been tested in a certain way, and what is still planned.

## What it does

- [Features](features.md): what Keep does and what is planned, under Home, Spending, Budget, Plan (with Investments, built for 0.5), Taxes (built for 0.6) and Settings.
- [Households](households.md): the people of a household, what each may do, the one-time codes, whose an account is, and the history of what people did (built for 0.7).
- [How Keep works out the numbers](numbers.md): the rules and rounding behind Plan's goals, emergency-fund gauge, cash flow and debt planner.
- [Taxes](taxes.md): the Taxes destination built for 0.6 (tax tags, payments and withholding, medical and charitable giving, gains by tax year, the document vault and the package for your preparer), the capital-gains summary built for 0.5 and the rules behind it, and what the tax tools will not do. Anvil Keep organizes information. It is not tax advice and does not e-file.
- [FAQ](faq.md): short answers to common questions.

## Installing

There is no release yet. The first public release will offer two formats: the Windows installer and the Linux tarball, each with the update package Settings › Updates takes. The other formats the shared desktop build can make (the portable ZIP, the AUR package, the single embedded Linux program) are not yet released.

- [Windows](install/windows.md): the per-user installer (built by the release workflow, not released).
- [Linux](install/linux.md): the tarball, with a menu entry and a background service (the same), and a note for Omarchy users.
- [Home server or web host](install/home-server.md): running it from a copy of the repository, with the setup wizard, and a household on one home server.
- [Docker](install/docker.md): the planned optional Docker Compose setup.
- [macOS](install/macos.md): planned for later, after Windows and Linux.

## Running it

- [Upgrading](upgrade.md): moving to a newer version safely, and what moving to 0.6 does to the files attached to transactions.
- [Backup and restore](backup-restore.md): encrypted backups, export and import, transfers and the document vault included.
- [Databases](databases.md): SQLite, MySQL 8 and MariaDB 11.8, Keep's tables, and the schema fingerprint.
- [Configuration](configuration.md): the settings you can change, the currency and the data folder.
- [Branding and themes](branding-theming.md): the themes, Custom, the fonts, your household's name and logo, and Keep's icon.

## AI

- [AI providers](ai-providers.md): Keep has no AI. What such help could be is only defined, and nothing is built.

## Privacy, security and design

- [Privacy](privacy.md): local-first, no telemetry, and what stays on your computer.
- [Security model](security-model.md): how the app protects your data, and what it does not protect against.
- [Architecture](architecture.md): how the code is organized, and the shared packages from Anvil Books.
- [Release process](release-process.md): how versions are made.

## Other project files

- [README](../README.md), [CONTRIBUTING](../CONTRIBUTING.md), [SECURITY](../SECURITY.md), [CODE_OF_CONDUCT](../CODE_OF_CONDUCT.md) and [CHANGELOG](../CHANGELOG.md).

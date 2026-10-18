# Anvil Keep

Anvil Keep is a free, open-source, local-first personal finance companion. It is meant for a person or a household who wants a private, no-subscription way to see where their money goes, plan ahead, and get their paperwork in order for tax time. Your data lives on your own machine by default. It is meant to use plain language, with no accounting jargon.

Anvil Keep is not affiliated with any other product or company named Anvil.

> **Pre-release scaffold. Nothing is installable yet.**
>
> This repository holds the starting structure of the project and its documentation. There is no download, no installer and no release. Everything on this page marked "planned" is a plan, not a feature. Do not use it to keep real financial records.
>
> Version numbers will start at 0.1.0, and everything before 1.0 is pre-release: it may change without notice.

## Who it is for

A person or household who wants a private replacement for a budgeting app, and for the organizing half of tax software: tracking spending, bills, debts, savings and investments, and keeping the documents and figures needed at tax time in one place. You run it on your own computer, or on a small server you control. You never pay a subscription.

## Principles

These are settled. They guide every decision, and the project's review rules enforce them.

- **Free and open source, with no paywall.** No feature sits behind a payment.
- **No telemetry and no ads.** The app does not phone home. Any check for updates is something you start, and it is documented.
- **Local-first.** Your data lives on your own machine by default. Nothing is sent anywhere unless you choose a feature that needs it.
- **You own your data.** Full export in plain formats, and encrypted backups you can restore.
- **All math is done in code.** Amounts and tax figures come from exact calculations in the program, never from an AI.
- **AI is optional, and it only drafts.** It stays hidden until you turn it on. It suggests; a person confirms every step.
- **A strict Content Security Policy.** This is a browser rule that lets the app load code and styles only from itself. There are no inline scripts or styles, and nothing comes from a CDN or any other outside website.
- **A calm interface.** Eight themes plus Custom, each with a light and a dark mode. Anvil Keep will open in the Glacier theme.

## The five destinations

Anvil Keep is planned to have five places to go, plus Settings. The scaffold already has them as empty placeholder pages.

| Destination | What it is for |
|---|---|
| **Home** | A calm summary of where you stand, with a plain promise about where your data is stored. |
| **Spending** | Accounts, imports, categories, rules, search and reports. |
| **Budget** | Monthly budgets, recurring bills and subscriptions. |
| **Plan** | Net worth, goals, cash flow, getting out of debt, and investments. |
| **Taxes** | Deductions, documents, estimates, and forms you print. |
| **Settings** | Households, themes, backups, privacy and AI. |

## What it is meant to do

All of this is planned. None of it is built or verified. See [features](docs/features.md) for the full list, grouped by destination.

- Accounts, and importing bank and card statements (OFX, QFX and CSV), with rules that learn how you sort things.
- Monthly budgets with rollover and an optional envelope mode. Recurring bills and subscriptions, with candidates to cancel, and a bill calendar.
- Net worth and savings goals, including an emergency-fund gauge, and a 30-day cash-flow projection.
- A get-out-of-debt planner that compares the snowball and avalanche methods, with payoff dates and interest saved.
- Investments, including crypto, with lots and cost basis.
- Taxes: deduction tracking, a document vault, estimated tax checks, capital gains, and a year-round 1040 estimator. It would print a return onto the IRS's own fillable PDFs for paper filing, import prior-year returns from PDF, and offer AI-assisted preparation that only drafts.
- Reports and CSV export. Search, rules and bulk recategorizing.
- Households, and local encryption.
- A five-minute first run with sample data, that works well on a phone.

**Taxes: not tax advice, and no e-filing.** Anvil Keep will organize information and print forms. It is not tax advice and does not e-file. Read [the taxes page](docs/taxes.md) for what it plans to do and what it will not.

## Install paths (all planned)

You cannot install Anvil Keep today. These are the paths being designed.

| Path | What it will be | Status |
|---|---|---|
| Desktop app | One program you click to start. Windows and Linux first, macOS later. Your data stays in a folder on your own computer. | Planned |
| Home-server or web-host ZIP | A ZIP file for a small server at home or ordinary web hosting. You upload it, then finish setup in your browser with a setup wizard. | Planned |
| Docker Compose | An optional file for people who already run containers. It will never be required. | Planned |

Databases: SQLite is the default, for one person or one household on one computer. MySQL 8 and MariaDB 11.8 are for people who self-host on a server. All planned.

## Documentation

Start with the [documentation index](docs/README.md). Every page is a stub for now and says so at the top.

- What it does: [features](docs/features.md), [taxes](docs/taxes.md), [FAQ](docs/faq.md)
- Installing: [Windows](docs/install/windows.md), [Linux](docs/install/linux.md), [home server or web host](docs/install/home-server.md), [Docker](docs/install/docker.md), [macOS](docs/install/macos.md)
- Running it: [upgrading](docs/upgrade.md), [backup and restore](docs/backup-restore.md), [databases](docs/databases.md), [configuration](docs/configuration.md), [branding and themes](docs/branding-theming.md)
- AI: [AI providers](docs/ai-providers.md)
- How it works: [privacy](docs/privacy.md), [security model](docs/security-model.md), [architecture](docs/architecture.md), [release process](docs/release-process.md)

## License

Anvil Keep is licensed under the GNU Affero General Public License, version 3 or any later version (AGPL-3.0-or-later). The full text is in [LICENSE](LICENSE).

In plain words: you may use, study, change and share it for free. If you share a changed copy, or run a changed copy for other people over a network, you must offer them your source code under the same license. This summary is not legal advice. The license text is what counts.

## Contributing

Contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first. Contributors sign off each commit under the [Developer Certificate of Origin](DCO) (DCO). There is no contributor agreement. Everyone taking part is expected to follow the [Code of Conduct](CODE_OF_CONDUCT.md).

To report a security problem, follow [SECURITY.md](SECURITY.md). Please do not open a public issue for it.

## Related project

Anvil Books is a sibling project: a planned bookkeeping, invoicing and proposals app for freelancers and small businesses. It is separate, and is not part of this repository.

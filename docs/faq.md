# Frequently asked questions

Status: describes 0.1, a pre-release, with 0.2, 0.3, 0.4 and 0.5 built in the repository and not released.

Short answers to common questions.

## Can I install Anvil Keep now?

Not as a release: none has been made, and no package has been published. It runs from a copy of the repository (see [home server or web host](install/home-server.md)). The Windows installer and the Linux tarball can be built by the project's release workflow, which has not been started for Keep; Keep's desktop trial on GitHub has tried the portable folder on Windows and Linux, not the installer or the tarball. Do not use it for real financial records before a release.

## Will it cost money?

No. It is free and open source, under the AGPL-3.0-or-later license, with no paywall. No feature will sit behind a payment.

## Where will my data live?

On your own machine, by default. Anvil Keep is local-first. See [privacy](privacy.md).

## Does it send my data anywhere?

No. There is no telemetry and there are no ads, and the app never checks for updates by itself. The one exception is optional AI help, if you set it up yourself and choose a provider.

## Who owns my data?

You do. Settings › Export downloads everything as one file, and encrypted backups can be restored on a new install, transfers included. Built for 0.3 and not released: transactions, budgets and categories as CSV files, from Spending. See [backup and restore](backup-restore.md) and [features](features.md).

## Does it use AI?

Only if you turn it on. AI is optional and hidden until you set it up, and it only makes drafts. All math is done in code, never by the AI. See [AI providers](ai-providers.md).

## Is it financial advice?

No. Plan's goals, emergency-fund gauge, cash flow and debt planner (built for 0.4, not released) show arithmetic on your own records and how it was done. They do not recommend a target, an amount or which debt to pay first, and a lender's own figures can differ from the planner's. See [how Keep works out the numbers](numbers.md).

Investments (built for 0.5, not released) are not investment advice either: Keep records what you enter and does the arithmetic, and never suggests a trade, a holding or a tax position. It shows no annualized return, no comparison with an index and no allocation target. Its gains pages say how each figure is worked out, under Gains › How Keep works out gains.

## Will it do my taxes?

It will help you get ready. Built for 0.5 (not released): a capital-gains summary for a tax year, shaped to be compared with your broker's year-end form, which is the authority; it does not work out wash sales. Later: deduction tracking through the year and a year-end summary for your tax preparer. Anvil Keep organizes information. It is not tax advice, it does not fill in or print tax forms, and it does not e-file. See [taxes](taxes.md).

## Will it connect to my bank?

No. You download a statement file from your bank's website (OFX, QFX or CSV) and import it; Keep reads only the files you choose. Nothing connects to your bank for you.

## Which databases does it support?

SQLite (the default), MySQL 8 and MariaDB 11.8. See [databases](databases.md).

## What is the difference between Anvil Keep and Anvil Books?

Anvil Keep is for personal and household money. Anvil Books is a separate, sibling project for bookkeeping, invoicing and proposals for freelancers and small businesses. They are separate projects with separate repositories.

## How do I report a security problem?

Privately. Follow [SECURITY.md](../SECURITY.md).

## How can I help?

Read [CONTRIBUTING.md](../CONTRIBUTING.md). Contributions are signed off under the Developer Certificate of Origin.

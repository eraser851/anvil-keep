# Anvil Keep

Anvil Keep is a free, open-source, local-first personal finance companion. It is meant for a person or a household who wants a private, no-subscription way to see where their money goes, plan ahead, and get their paperwork in order for tax time. Your data lives on your own machine by default. It is meant to use plain language, with no accounting jargon.

Anvil Keep is not affiliated with any other product or company named Anvil.

> **Pre-release. No version has been released.**
>
> Version 0.1 keeps track of your accounts, imports the statement files you download from your bank, sorts transactions into categories and shows your balances. Versions 0.2, 0.3, 0.4, 0.5, 0.6 and 0.7 are built in this repository and are not released: budgets, bills and subscriptions, rules, reconciling against a statement, export, reports, savings goals, cash flow, a debt planner, attachments, an app lock, investments with lots, cost basis and gains, tax tags, payments and withholding, an encrypted vault for tax documents, a year-end package for a tax preparer, households with a role for each person, a passphrase for the documents, and more (below). The preview `0.4.0-preview.1` was built by the release workflow on December 14, 2026 and not published; no preview of 0.3 was built. The next version meant to be built is `0.5.0-preview.1`. It runs from a copy of this repository. The first public release will offer two formats, the Windows installer and the Linux tarball; both can be built by the project's own workflows, and there is no download. Everything on this page marked "planned" is a plan, not a feature. Do not use it to keep real financial records before a release.
>
> Everything before 1.0 is pre-release: it may change without notice.

## A look at it

These pictures are of the made-up Moreno household that Keep offers as sample data on its first run, in the Glacier theme, taken on December 23, 2026 with the clock held at December 15, 2026 (the Taxes picture at December 18, 2026). The sample has no investments, no debt terms and no tax records: the investment accounts, their activity and prices, the debts' rates and minimums, and the tax tags, payments and gift not in money are the made-up ones of the project's tests, added on top. The reconciliation is one statement in, with a $2.00 bank fee not typed yet.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-home-dark-desktop.png">
  <img src="docs/images/keep-home-light-desktop.png" width="820" alt="Home, partway down: the end of What needs doing (the October statement of Everyday Checking not finished reconciling; MWIDX, where Keep has 165.198708 and the positions file 165.512300; Lantern Mills Group with no price, valued at cost, $410.00), then cash $25,015.48, credit cards minus $1,602.97, investments $60,405.38 in 5 accounts, and a net worth of $68,945.70, above the chart of money in and out from July to December.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-reconcile-dark-desktop.png">
  <img src="docs/images/keep-reconcile-light-desktop.png" width="820" alt="Reconciling Everyday Checking against the statement ending October 19, 2026: the statement says $5,545.58, the ticked balance is $5,547.58, a difference of minus $2.00, with a list of what may be missing.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-reports-net-worth-dark-desktop.png">
  <img src="docs/images/keep-reports-net-worth-light-desktop.png" width="820" alt="Spending, Reports, Net worth: a line of net worth at each month end from $52,584.22 on November 30, 2025 to $68,945.70 on October 31, 2026, a dashed line for the investment accounts, and the table behind it with an Investments column.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-budget-dark-desktop.png">
  <img src="docs/images/keep-budget-light-desktop.png" width="820" alt="The budget for October 2026: $5,780.00 budgeted in 24 categories, $5,075.98 spent, $2,295.18 left with $1,591.16 carried in, and one category over.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-budget-dark-phone.png">
  <img src="docs/images/keep-budget-light-phone.png" width="300" alt="The same budget on a phone: each category on two lines, its name and what is left, then its bar and what was spent of what was available; categories near the limit are marked.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-plan-debt-dark-desktop.png">
  <img src="docs/images/keep-plan-debt-light-desktop.png" width="820" alt="Plan, Debt: the three debts paid off from December 15, 2026 with $200.00 extra a month. Snowball, avalanche and your own order are each $664.47 a month and debt-free in March 2029, after 27 months, with $1,355.98, $1,355.98 and $1,360.63 of interest; minimums only is debt-free in April 2032, after 64 months, with $2,823.54 of interest.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-plan-holdings-dark-desktop.png">
  <img src="docs/images/keep-plan-holdings-light-desktop.png" width="820" alt="Plan, Investments, Holdings on October 31, 2026: Harborview Brokerage's five holdings, each with its quantity, price and its date, value, basis, and gain or loss. Lantern Mills Group has never been priced and is valued at its cost, $410.00; MWIDX is marked where the positions file says 165.512300; the account's holdings are $7,420.83 on a basis of $6,498.94, a gain of $921.89, 14.2%.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-plan-gains-dark-desktop.png">
  <img src="docs/images/keep-plan-gains-light-desktop.png" width="820" alt="Plan, Investments, Gains, the summary for tax year 2026: short term, 6 pieces, $2,984.16 of net proceeds on a basis of $2,963.60, a gain of $20.56; long term, 3 pieces, $6,694.68 on $5,850.83, a gain of $843.85. Below it, what is left out of the totals (one piece with its basis missing, one in a tax-advantaged account) and the first of the pieces.">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/keep-taxes-year-dark-desktop.png">
  <img src="docs/images/keep-taxes-year-light-desktop.png" width="820" alt="Taxes, Year, partway down, for tax year 2026: Tags by purpose lists Medical and dental, 34 items, $1,194.37; Charitable giving, 3 items, $102.99; Estimated payment: federal, 2 items, $184.00; and Childcare, 11 items, $3,805.00. Below it, Medical: $1,194.37 in 34 items, $225.50 paid from Everyday Cash Mastercard, $688.87 from Everyday Checking and $280.00 from Health savings (HSA); and Charitable giving: $102.99 given in 3 gifts, $85.00 not in money at the value stated, $187.99 together, and 4 gifts with no document in the vault.">
</picture>

That is one theme of twelve: [branding and themes](docs/branding-theming.md#four-of-the-themes) shows Home in four others.

## Who it is for

A person or household who wants a private replacement for a budgeting app, and for the organizing half of tax software: tracking spending, bills, debts, savings and investments, and keeping the documents and figures needed at tax time in one place. You run it on your own computer, or on a small server you control. You never pay a subscription.

## Principles

These are settled. They guide every decision, and the project's review rules enforce them.

- **Free and open source, with no paywall.** No feature sits behind a payment.
- **No telemetry and no ads.** The app does not phone home. Any check for updates is something you start, and it is documented.
- **Local-first.** Your data lives on your own machine by default. Nothing is sent anywhere unless you choose a feature that needs it.
- **You own your data.** Full export in plain formats, and encrypted backups you can restore.
- **All math is done in code.** Amounts and tax figures come from exact calculations in the program, never from an AI.
- **No AI.** Keep has none, and sends nothing to an AI service.
- **A strict Content Security Policy.** This is a browser rule that lets the app load code and styles only from itself. There are no inline scripts or styles, and nothing comes from a CDN or any other outside website.
- **A calm interface.** Twelve themes plus Custom, each with a light and a dark mode. Anvil Keep opens in the Glacier theme.

## Where things are

Anvil Keep has five places to go, plus Settings. Taxes was left out of the navigation until it was built; in this repository (built for 0.6, not released) it is back, after Plan.

| Destination | What it is for | In 0.1 |
|---|---|---|
| **Home** | A calm summary of where you stand, with a plain promise about where your data is stored. | Today's balances by kind of account, cash, credit cards, what you own less what you owe, and what needs a category. Built for 0.4, not released: a line for each account cash flow warns about, and the emergency-fund gauge's line. Built for 0.5, not released: investment accounts at their cash plus holdings, and two lines about their holdings. |
| **Spending** | Accounts, imports, categories, rules, search and reports. | Transactions with filters and search, the month's money in and out by category, accounts, imports, categories, transfers, and categorizing many at once. Built for 0.3, not released: reconciling against a statement, export, importing from another app, and Reports. Built for 0.4, not released: attachments on a transaction. Built for 0.5, not released: the four investment account kinds, and the net-worth report with investments. |
| **Budget** | Monthly budgets, recurring bills and subscriptions. | Built for 0.2, not released: monthly budgets with rollover and envelope mode, a bill calendar, and what repeats. |
| **Plan** | Goals, cash flow, getting out of debt, and investments. | Built for 0.4, not released: Goals with the emergency-fund gauge, Cash flow, and Debt, the payoff planner. Built for 0.5, not released: Investments (holdings, activity, securities, gains and prices). Net worth over time is in Spending › Reports (built for 0.3, not released; investments counted from 0.5). |
| **Taxes** | Gathering your records by tax year, and a package for your tax preparer. | Built for 0.6, not released: Year, Tags, Documents (an encrypted vault), Payments, Gains and Package (a ZIP for your tax preparer). |
| **Settings** | People, themes, backups and privacy. | Appearance (twelve themes, two dark-only presets and Custom, and a look for everyone), your household's name and logo, encrypted backups, export and updates. Built for 0.4, not released: Security, the app lock. Built for 0.7, not released: People, and Documents passphrase. |

## What 0.1 does

See [features](docs/features.md) for the full list, grouped by destination.

- **Accounts** of every kind, each with an opening balance on a day you choose; each account's balance today and on any day. Accounts are archived, never deleted while they hold transactions.
- **Importing statements** you download yourself: OFX, QFX and CSV. OFX accounts are matched by the bank's ids; CSV columns are matched once per account, with a preview, and remembered. Possible duplicates are shown for you to keep or skip, never dropped silently, and an import can be undone as a whole.
- **Transactions** you can add, edit and delete, with every change kept in their history, and **transfers** between your own accounts as linked pairs that never count as spending.
- **Categories** in groups, from a starter set, and **categorizing** one at a time or many at once.
- **Encrypted backups, export, setup and sign-in, themes and the desktop build** from the platform Anvil Keep shares with Anvil Books. See [backup and restore](docs/backup-restore.md).

## Built for 0.2

In this repository, not released: split transactions, tidy payee names, rules that learn how you sort things, monthly budgets with rollover and an optional envelope mode, recurring bills and subscriptions with a bill calendar, Home's summary, and sample data for a first look. See [features](docs/features.md).

## Built for 0.3

In this repository, not released (0.3 is meant to be the first public preview): a time zone for the install (Settings › General), so "today" is your day and not UTC's; Settings › About, with the license and the source code; reconciling an account against a statement, a CSV export of transactions, budgets and categories, importing from another app (YNAB, Mint or Monarch, and QIF files), Spending › Reports (spending by category over time, money in and out, and net worth over time, each with its table and a CSV file), a six-month chart and "What needs doing" on Home, a category picker on each row of the import review, and the budget's pace. See [features](docs/features.md).

## Built for 0.4

In this repository, not released: **Plan** is back in the navigation with three tabs. **Goals:** savings goals with their money in a whole account, earmarked inside one, or recorded by hand, each with what it needs a month and its pace, and the emergency-fund gauge (how many months of your essential spending it covers). **Cash flow:** the next 30, 60 or 90 days of the accounts you pay from, day by day, with a warning when an account would go below the cushion you set. **Debt:** a payoff planner that compares snowball, avalanche and your own order side by side, then tracks the plan you keep against your real balances. Recurring bills gain an end date, "Skip this one" and one-time expected items. **Attachments:** receipts and other files kept with a transaction (PDF, JPEG, PNG or WebP), carried by backups and exports. **The app lock** (Settings › Security): Keep asks for your password again after 5, 15 or 60 minutes without use. Home's "What needs doing" starts with the low-balance warning and the gauge. See [features](docs/features.md) and [how Keep works out the numbers](docs/numbers.md).

**Not financial advice.** The planning tools show arithmetic on your own records and how it was done. They do not tell you what to save, which debt to pay first or what to do with your money, and a lender's own figures can differ from the planner's.

## Built for 0.5

In this repository, not released: **investments**, with crypto. Four account kinds (brokerage, retirement, crypto exchange and crypto wallet; an HSA uses Retirement), each with its cash and its holdings. **Plan › Investments:** Holdings on any day, a holding's own page with its lots, the activity of every kind (buys, sales, dividends and reinvestments, interest, fees, splits and reverse splits with cash in lieu, symbol changes, transfers between your own accounts and wallets, received coins, coin-for-coin trades, opening positions) with a preview before saving, chosen lots, average cost for funds, your own securities, prices typed or read from a price file or a broker's positions file, and an activity importer for any broker's or exchange's CSV that is undone as a whole. **Gains:** realized and unrealized gains, the value by type, a capital-gains summary for a tax year, received coins, and an in-app page, "How Keep works out gains", with every rule behind them. Quantities (up to 18 decimal places) and prices (up to 12) are exact; lots and sale pieces are worked out by replaying the activity and stored, and `php artisan keep:lots:verify` works them out again and compares, changing nothing. Investments count in Home, Spending › Accounts and the net-worth report; buying and selling is never spending. Keep makes no network call for any of it. See [features](docs/features.md#plan) and [taxes](docs/taxes.md#the-capital-gains-summary).

**Not tax or investment advice.** Every investment page says: "Keep records what you enter and does the arithmetic. It is not tax or investment advice." Keep never suggests a trade, a holding or a tax position, shows no annualized return or index comparison, and does not work out wash sales. The gains summary is not a tax form: your broker's year-end form is the authority.

## Built for 0.6

In this repository, not released, and tested on SQLite, MySQL 8.0 and MariaDB 11.8: **Taxes** is back in the navigation, after Plan, with six tabs. **Year:** for a tax year, each tax tag's items and total by purpose, medical by the account that paid it, charitable giving (money, and gifts not in money at the value you state), payments and withholding, gains by term and money in by category, each total opening the list that adds up to it. **Tags:** tax tags beside the category, from a starter list of fifteen (none ticked) or your own, added by hand, by a category or by a rule; a tag you take off an item is never added to it again by a rule or a category. **Payments:** estimated payments, each counted in the tax year it is for, with a target you type if you want one and "paid less your target", a subtraction; withholding from the paycheck lines you tagged. **Gains:** Plan › Investments › Gains for the tax year. **Documents:** the year's papers in a vault; tax documents and the files attached to transactions are encrypted on disk with libsodium, each file with its own key, and a document or attachment whose file can't be opened is marked (**Check the files** reads every one). **Package:** one ZIP for your tax preparer, made when you ask: `summary.pdf`, a CSV per section with a reference on every row, `manifest.json`, and the year's documents, decrypted, only if you tick them. When an install moves to 0.6, the files attached to transactions before it are encrypted into the vault one by one, each checked before its plain copy is removed. See [taxes](docs/taxes.md) and [upgrading](docs/upgrade.md#upgrading-to-06).

**What the encryption protects, and what it doesn't.** A single stored file or a copied `vault` folder opens nothing on its own, an export carries the files encrypted and without the key that opens them, and a backup opens nothing without its key file or passphrase. On a default install the application key (`app.key`) is in the data folder too, so someone who can read the whole data folder can open every document. From 0.7 (not released), the owner can put a passphrase on the documents, so that they can't (below). See [security model](docs/security-model.md#the-vault).

**Taxes: not tax advice, and no e-filing.** Every Taxes page says: "Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything." Keep does not decide what counts on a return and does not fill in a tax form; your preparer and the official forms are the authority. Read [the taxes page](docs/taxes.md) for what is built and what it will not do.

## Built for 0.7

In this repository, not released: **a household on one install.** The owner adds people in Settings › People, each with their own sign-in: a member changes the household's records, a viewer looks and changes nothing. A new person signs in with a one-time code and chooses a password. An account can be **Shared** or one person's, and Accounts, Home, Spending and Reports show the figures for everyone, for what is shared or for one person's own accounts; everyone still sees every account. The history says who did what. **A passphrase for the documents** (Settings › Documents passphrase, off until the owner turns it on): with it, tax documents and attachments open only with the passphrase or a recovery key, even for someone who has the whole data folder. Titles, names, accounts and figures stay readable in the database, which Keep does not encrypt. **If you forget the passphrase and lose the recovery key, your documents can't be opened by anyone: not by you, not by Keep, not by anyone who works on it.** See [households](docs/households.md) and [security model](docs/security-model.md#the-documents-passphrase).

## What it is meant to do later

All of this is planned. None of it is built.

- Investments, later: presets for particular brokers' and exchanges' files, and OFX and QFX investment statements.

## Install paths

There is no release and no download yet. The first public release will offer two formats: the Windows installer and the Linux tarball.

| Path | What it is | Status |
|---|---|---|
| Desktop app | A per-user installer on Windows; a tarball that installs for one person (with a menu entry and a background service) on Linux. Your data stays in a folder on your own computer, and it listens only to your computer (port 48081). macOS later. | Built by the release workflow from the shared desktop build, not released. Keep's desktop trial passed on GitHub for the portable folder on Windows and Linux; its install trials (the installer and the tarball) have not been started for Keep. Not yet released, and not in a release: the portable ZIP and the AUR package. |
| Home server or web host | A copy of the repository on a small server at home or ordinary web hosting, finished in your browser with the setup wizard. | Works from a checkout; a release ZIP is planned. |
| Docker Compose | An optional file for people who already run containers. It will never be required. | Planned |

Databases: SQLite is the default, for one person or one household on one computer. MySQL 8 and MariaDB 11.8 are for people who self-host on a server. See [databases](docs/databases.md) for what has been tested on each.

## Documentation

Start with the [documentation index](docs/README.md). Each page says at the top what it describes and how far it is built.

- What it does: [features](docs/features.md), [how Keep works out the numbers](docs/numbers.md), [taxes and the capital-gains summary](docs/taxes.md), [households](docs/households.md), [FAQ](docs/faq.md)
- Installing: [Windows](docs/install/windows.md), [Linux](docs/install/linux.md), [home server or web host](docs/install/home-server.md), [Docker](docs/install/docker.md), [macOS](docs/install/macos.md)
- Running it: [upgrading](docs/upgrade.md), [backup and restore](docs/backup-restore.md), [databases](docs/databases.md), [configuration](docs/configuration.md), [branding and themes](docs/branding-theming.md)
- AI (there is none): [AI providers](docs/ai-providers.md)
- How it works: [privacy](docs/privacy.md), [security model](docs/security-model.md), [architecture](docs/architecture.md), [release process](docs/release-process.md)

## License

Anvil Keep is licensed under the GNU Affero General Public License, version 3 or any later version (AGPL-3.0-or-later). The full text is in [LICENSE](LICENSE).

In plain words: you may use, study, change and share it for free. If you share a changed copy, or run a changed copy for other people over a network, you must offer them your source code under the same license. This summary is not legal advice. The license text is what counts.

## Contributing

Contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first. Contributors sign off each commit under the [Developer Certificate of Origin](DCO) (DCO). There is no contributor agreement. Everyone taking part is expected to follow the [Code of Conduct](CODE_OF_CONDUCT.md).

To report a security problem, follow [SECURITY.md](SECURITY.md). Please do not open a public issue for it.

## Related project

Anvil Books is a sibling project: a bookkeeping, invoicing and proposals app for freelancers and small businesses, in its own repository. The two share a platform: Anvil Keep holds a pinned copy of Books' shared packages (`packages/core`, `packages/platform` and `packages/ui`), checked file by file against `packages/SHARED.lock`. See [architecture](docs/architecture.md).

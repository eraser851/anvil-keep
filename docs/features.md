# Features

Status: 0.1, a pre-release. The features marked **Built in 0.1** exist and are tested; everything else is planned for later versions and is not built. No version has been released.

This page lists what Anvil Keep does and is planned to do, grouped under its five destinations (Home, Spending, Budget, Plan and Taxes) and Settings. It is written in plain language, with no accounting jargon.

## Home

Built in 0.1:

- **Today's balances,** grouped as checking, savings and cash; credit cards; loans; and other, each group with its subtotal. Archived accounts are left out.
- **Four tiles:** cash, what you owe on credit cards, what you own less what you owe, and how many transactions need a category, with a link to them.
- **Before any account exists,** a short start panel instead of tiles of zeros: add your first account, import a statement, give transactions categories. There is no sample data.
- **A plain promise** that your data stays on your computer, with the folder it is kept in.
- For the owner, a reminder to set up backups and to keep a copy of the backup key, until it is done.

Planned: upcoming bills, budget progress and a net-worth trend (0.2 and later).

## Spending

Spending has four tabs: Transactions, Accounts, Imports and Categories.

Built in 0.1:

- **Accounts:** checking, savings, credit card, cash, loan and other. Each has a name, a kind, an opening balance on a day you choose (as "I had" or "I owed", so you never type a minus sign), an optional bank and only the last four digits of the number. An account's page shows its balance today and on any day you choose, its money in and out this month, its bank files, and its transactions with the balance after each. Accounts are archived, never deleted while they hold transactions; archiving one that still has a balance asks you to confirm and names the amount.
- **Transactions:** add one by hand ("Money out" or "Money in" and a positive amount), edit it, or delete it after a confirm that shows the balance before and after. Every change is kept in the transaction's history: who, when, and what changed from what.
- **Transfers** between your own accounts: added as a linked pair, or marked on a transaction you imported. Keep looks in the other account for the same amount the other way within five days and offers the closest one, or adds the other side. A transfer moves both balances and never counts as money in or out. It can be unlinked.
- **The list:** every transaction, newest first, filtered by account, category, month and search (payee, the bank's text, memo or amount). A transfer shows once with both accounts; filtered to one account, each side is its own row.
- **The month's money in and out,** and the same by category, with transfers left out and a refund lowering its own category.
- **Categories:** a starter set of 29 categories in 10 groups (Income, Home, Bills, Food and so on), each money in or money out. Add, rename and retire them; delete one only if it was never used; bring a retired one back.
- **Categorizing,** one transaction at a time or many at once: tick them and choose one category. Transactions that need a category are counted and one click away.
- **Importing a statement** you downloaded from your bank:
  - **OFX** (1.x and 2.x) **and QFX:** each account in the file is matched by the bank's ids, or Keep suggests one of yours by bank and last four digits and you choose it once; or a new account is added from the file, or the account is skipped. The bank's own balance is shown beside Keep's.
  - **CSV:** you match the columns once per account (date, payee, amount, or money out and money in, memo), with a preview of the file and of how Keep reads it; Keep guesses them and the date format, says why, and remembers them for the account. When the file's columns change, it asks again.
  - **Duplicates:** for OFX, a transaction whose bank id is already in Keep is skipped and counted; for CSV, a row with the same date, amount and bank description is a possible duplicate, shown beside what it matches for you to skip or keep. Nothing is dropped silently, and a skipped row can be kept after all. A transaction you deleted is recognized if it comes back.
  - **Rows that can't be read** are listed with the reason, and nothing is imported before a review.
  - **Undo:** an import is undone as a whole, at any time, with a confirm that says what changed since.

Planned: learning rules for categories and tidy payee names (0.2), reports and CSV export of transactions.

## Budget

Planned (0.2 and later); the page says "Planned":

- Monthly budgets by category, with rollover, and an optional envelope mode.
- Recurring bills and subscriptions, with candidates to cancel, and a bill calendar.

## Plan

Planned; the page says "Planned":

- Net worth over time, goals with an emergency-fund gauge, and a 30-day cash-flow projection.
- A get-out-of-debt planner comparing the snowball and avalanche methods.
- Investments, including crypto, with lots and cost basis.

## Taxes

Planned; the page says "Planned". Anvil Keep will organize information and print forms. It is not tax advice and does not e-file. See [taxes](taxes.md).

## Settings

Built in 0.1, from the shared platform that Anvil Books also uses:

- **Appearance:** light, dark or follow the device; the eight themes (Glacier by default) and Custom; heading and body fonts.
- **Household:** the household's name (shown at the top of Home), an optional address, a logo and an accent color.
- **Backups:** encrypted backups with a key file or a passphrase, made every day and whenever you ask, checked after they are made, kept by a retention rule, and restored on a new install's setup page. See [backup and restore](backup-restore.md) for one limit in 0.1.
- **Export:** everything in the install as one file, to bring into another install of the same version.
- **Updates:** installing a newer desktop version from an update package you downloaded.
- **Setup:** a setup wizard (with a setup code) that asks where the data is kept, makes the owner's account, asks the household's name and the install's one currency.

Planned: households with several people, local encryption of the data file, and optional AI help (hidden until set up). See [AI providers](ai-providers.md).

## Across the whole app

- It works on a phone as well as on a computer: the screens were checked at 1280 and 390 pixels wide.
- All math is done in code, with exact decimal numbers; money is stored in whole cents.
- A strict Content Security Policy: no inline script or style, nothing from another site.
- No telemetry, no ads and no paywall. See [privacy](privacy.md).

See also: [documentation index](README.md), [taxes](taxes.md), [FAQ](faq.md).

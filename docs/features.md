# Features

Status: 0.1, a pre-release, with 0.2 built and 0.3 being built. The features marked **Built in 0.1** and **Built for 0.2** exist and are tested, with the fixes of 0.3's first step (marked "Keep 0.3"); everything else is planned for later versions and is not built. No version has been released.

This page lists what Anvil Keep does and is planned to do, grouped under its five destinations (Home, Spending, Budget, Plan and Taxes) and Settings. It is written in plain language, with no accounting jargon.

## Home

Built in 0.1:

- **Today's balances,** grouped as checking, savings and cash; credit cards; loans; and other, each group with its subtotal. Archived accounts are left out of today's figures (they still count in the months they were open).
- **Four tiles:** cash, what you owe on credit cards, what you own less what you owe, and how many transactions need a category, with a link to them.
- **A plain promise** that your data stays on your computer, with the folder it is kept in.
- For the owner, a reminder to set up backups and to keep a copy of the backup key, until it is done.

Built for 0.2:

- **The month's budget:** spent of budgeted in the categories with an amount, what is left with what rolled over, and the categories over.
- **Bills due in the next 7 days,** transfers marked, the next paycheck shown apart, and anything not seen yet.
- **Before any account exists,** a welcome with "Add your first account" and "Import a statement", and below them **"Look around with sample data":** the Moreno household's twelve months, made up, with budgets, rules, bills and subscriptions. While it is there every page says "Sample data", and adding an account or importing asks you to remove it first. Removing it deletes exactly what it added.

Planned: a net-worth trend (0.3).

## Spending

Spending has six tabs: Transactions, Accounts, Imports, Categories, Rules and Subscriptions.

Built in 0.1:

- **Accounts:** checking, savings, credit card, cash, loan and other. Each has a name, a kind, an opening balance on a day you choose (as "I had" or "I owed", so you never type a minus sign), an optional bank and only the last four digits of the number. An account's page shows its balance today and on any day you choose, its money in and out this month, its bank files, and its transactions with the balance after each. Accounts are archived, never deleted while they hold transactions. An archived account leaves the lists and the pickers, and its transactions still count in every month they happened. Archiving one that still has a balance names the amount and asks for the day it closed (Keep 0.3): it counts in your totals up to that day.
- **Transactions:** add one by hand ("Money out" or "Money in" and a positive amount), edit it, or delete it after a confirm that shows the balance before and after. Every change is kept in the transaction's history: who, when, and what changed from what.
- **Transfers** between your own accounts: added as a linked pair, or marked on a transaction you imported. Keep looks in the other account for the same amount the other way within five days and offers the closest one, or adds the other side. A transfer moves both balances and never counts as money in or out. It can be unlinked.
- **The list:** every transaction, newest first, filtered by account, category, month and search (payee, the bank's text, memo or amount; capitals and accented letters match either way on every database). A transfer shows once with both accounts; filtered to one account, each side is its own row. Archived accounts' transactions are listed too, so a month's list adds up to its totals.
- **The month's money in and out,** and the same by category, with transfers left out and a refund lowering its own category.
- **Categories:** a starter set of 29 categories in 10 groups (Income, Home, Bills, Food and so on), each money in or money out. Add, rename and retire them; delete one only if it was never used, on a transaction or in a budget (an amount, a rollover or money moved; Keep 0.3); bring a retired one back.
- **Categorizing,** one transaction at a time or many at once: tick them and choose one category. Transactions that need a category are counted and one click away.
- **Importing a statement** you downloaded from your bank:
  - **OFX** (1.x and 2.x) **and QFX:** each account in the file is matched by the bank's ids, or Keep suggests one of yours by bank and last four digits and you choose it once; or a new account is added from the file, or the account is skipped. The bank's own balance is shown beside Keep's.
  - **CSV:** you match the columns once per account (date, payee, amount, or money out and money in, memo), with a preview of the file and of how Keep reads it; Keep guesses them and the date format, says why, and remembers them for the account. When the file's columns change, it asks again.
  - **Duplicates:** for OFX, a row whose bank id, date and amount are already in Keep is skipped and counted; the same bank id with another date or amount is a new row, marked "The bank reused this id" (Keep 0.3), for banks that number each download anew. Bank ids match whatever their capital letters. For CSV, a row with the same date, amount and bank description is a possible duplicate, shown beside what it matches for you to skip or keep. Nothing is dropped silently, and every skipped row has "Import anyway", in the review and afterwards. A transaction you deleted is recognized if it comes back.
  - **One you typed** (Keep 0.3): a row with the same account and amount as a transaction you typed by hand, within five days, offers "Looks like one you typed", never ticked. Ticked, the two are matched: yours keeps its payee, category, memo and date, and takes the bank's text and id, so the next download of that row is already in Keep. The match is in the transaction's history, and undoing the import undoes it.
  - **Submitted twice:** pressing the import button twice imports the file once.
  - **Rows that can't be read** are listed with the reason, and nothing is imported before a review.
  - **Undo:** an import is undone as a whole, at any time, with a confirm that says what changed since.

Built for 0.2:

- **Split transactions:** a transaction split into two or more lines, each with a category and an amount (a line can be money back, a return at the till), adding up exactly. Spending, the budget and Home count each line in its own category. Changing a split transaction's amount asks where the difference goes (the largest line, another line, a new line, or by hand). A transfer is never split, and imports never split.
- **Tidy payee names:** on import the bank's text becomes a payee you can read ("COSTCO WHSE #0123 SAN LEANDRO CA" becomes "Costco Whse"); the bank's text is always kept. Settings turns it off, and tidies the payees you already have only if you ask.
- **Rules that learn:** after you rename a payee or choose a category by hand, Keep offers "Do this for every Costco Whse?", with how many others match. Nothing becomes a rule until you say so. Rules set the payee, the category, or mark a transfer to one of your accounts; they run in order on every import, and "Apply to past" changes only what still needs a category or still shows the bank's name, after a preview. Your own choices always win, and every change a rule makes is in the history with the rule named. **Spending › Rules** lists them in order, with how many transactions each set; edit, move up or down, turn off, delete.
- **Transfers found on import:** the review suggests linking a row with the same amount the other way in another of your accounts within five days, never ticked. A rule's transfer that can't be made (the other side is split into categories, say) is skipped: the row is imported as it is, and the review says why (Keep 0.3).
- **Subscriptions:** each with its cost a month and a year (exact by its rhythm), the yearly total, a price rise Keep saw, and your own Review flag; every column has its heading, and the name is the row's strongest text. Cancelled ones are listed apart and not counted.

Planned: reports and CSV export of transactions.

## Budget

Budget has two tabs: Month and Bills. Built for 0.2:

- **The month's budget:** an amount per money-out category, with group subtotals and a meter under each; what was spent, counted as Spending counts it; what is left; "Not budgeted" for spending in a category with no amount; and the money in you expect against what came in.
- **Setting a month up:** start from last month's amounts, the average of the last three months, or blank. A month you don't set copies the month before, so a budget is set once and carries on until you change it.
- **Rollover,** a switch per category: what is left, or overspent, carries into the next month, also through a month whose amount is $0.00 (Keep 0.3). Each category's page shows it month by month.
- **Envelope mode,** a household setting: "To assign" is the month's money in plus what wasn't assigned last month, less what is assigned; every category rolls over; overspending shows in red until money is moved to cover it, and each move is kept in the history.
- **Retired categories** keep their past budgets and drop out of new months. **Months before your first budget** show what you spent only.
- **Months you can open** (Keep 0.3): from the month of your first transaction to two years ahead. Another month, typed into the address, is "No such month".
- **Bills:** a month grid (a list on a phone) with each bill, subscription, paycheck and regular transfer on its day (a bill on the 31st is on a short month's last day, then on the 31st again; Keep 0.3), paid ones linked to the transaction that paid them, ones not seen yet marked (a payment that is deleted, or whose import is undone, is not seen yet again until it is back); and the next 30 days' totals.
- **What repeats:** Keep looks through the last 25 months of your history for the same payee at about the same amount on a steady rhythm (every week, every two weeks, twice a month, monthly, every three months or every year), after three sightings (two for yearly), and proposes each one for you to confirm or dismiss; a dismissed one isn't offered again. You can add one by hand too, including a regular transfer such as a card's autopay.

## Plan

Planned; the page says "Planned":

- Net worth over time, goals with an emergency-fund gauge, and a 30-day cash-flow projection.
- A get-out-of-debt planner comparing the snowball and avalanche methods.
- Investments, including crypto, with lots and cost basis.

## Taxes

Planned; the page says "Planned". Anvil Keep will organize information and print forms. It is not tax advice and does not e-file. See [taxes](taxes.md).

## Settings

Built in 0.1, from the shared platform that Anvil Books also uses (brought up to Books `f5d4234` in 0.2):

- **Appearance:** light, dark or follow the device; the eight themes (Glacier by default), the dark-only Terminal and Hearth, Custom, and Follow Omarchy on a Linux desktop; heading and body fonts; and, for the owner, one look for everyone.
- **Household:** the household's name (shown at the top of Home), an optional address, a logo and an accent color.
- **Backups:** encrypted backups with a key file or a passphrase, made every day and whenever you ask, checked after they are made, kept by a retention rule, and restored on a new install's setup page. See [backup and restore](backup-restore.md).
- **Export:** everything in the install as one file, to bring into another install of the same version.
- **Updates:** installing a newer desktop version from an update package you downloaded.
- **Sign-in, setup and the sidebar:** the sign-in and setup forms beside a panel with Keep's icon and its one line (a compact header above the form on a phone); for people who manage backups, a quiet line in the sidebar that says when the last backup was made, or that one failed or is overdue, with a link to Backups.
- **Setup:** a setup wizard (with a setup code) that asks where the data is kept, makes the owner's account, asks the household's name and the install's one currency.

Planned: households with several people, local encryption of the data file, and optional AI help (hidden until set up). See [AI providers](ai-providers.md).

## Across the whole app

- It works on a phone as well as on a computer: the screens were checked at 1280 and 390 pixels wide. From 0.2, a browser test (`npm run test:browser`) opens every page in the themes, light and dark, at 320 to 1280 pixels, and checks it with axe-core's WCAG 2.2 AA rules, the focus indicator and the layout.
- Empty pages show a small engraved drawing in the theme's quiet ink, above what to do next.
- All math is done in code, with exact decimal numbers; money is stored in whole cents.
- A strict Content Security Policy: no inline script or style, nothing from another site.
- No telemetry, no ads and no paywall. See [privacy](privacy.md).

See also: [documentation index](README.md), [taxes](taxes.md), [FAQ](faq.md).

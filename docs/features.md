# Features

Status: 0.1, a pre-release, with 0.2, 0.3 and 0.4 built in this repository. The features marked **Built in 0.1**, **Built for 0.2**, **Built for 0.3** and **Built for 0.4** exist and are tested, with the fixes of 0.3's first step (marked "Keep 0.3"). No version has been released: the next one meant to be built is the preview `0.4.0-preview.1`, and it has not been built as a release yet. Neither has a preview of 0.3.

This page lists what Anvil Keep does, grouped under its destinations (Home, Spending, Budget and Plan; Taxes joins them when it is built) and Settings. It is written in plain language, with no accounting jargon.

## Home

Built in 0.1:

- **Today's balances,** grouped as checking, savings and cash; credit cards; loans; and other, each group with its subtotal. Archived accounts are left out of today's figures (they still count in the months they were open).
- **Four tiles:** cash, what you owe on credit cards, what you own less what you owe, and how many transactions need a category, with a link to them (three from Keep 0.3: the count is in "What needs doing", and the third is labelled "Net worth").
- **A plain promise** that your data stays on your computer, with the folder it is kept in.
- For the owner, a reminder to set up backups and to keep a copy of the backup key, until it is done.

Built for 0.2:

- **The month's budget:** spent of budgeted in the categories with an amount, what is left with what rolled over, and the categories over.
- **Bills due in the next 7 days,** transfers marked, the next paycheck shown apart, and anything not seen yet.
- **Before any account exists,** a welcome with "Add your first account" and "Import a statement", and below them **"Look around with sample data":** the Moreno household's twelve months, made up, with budgets, rules, bills and subscriptions. While it is there every page says "Sample data", and adding an account or importing asks you to remove it first. Removing it deletes exactly what it added.

Built for 0.3:

- **What needs doing,** first, above the figures: how many transactions need a category (with the first few payees), each bill, subscription or paycheck not seen yet (with its date and amount), each category over its budget this month (by how much), and each statement to deal with: a reconciliation not finished, one changed since it was finished, or an account's next statement once its end date has passed (for accounts reconciled before). Each line links to where it is done; with nothing to do, it says so.
- **The figures** are Cash, Credit cards and **Net worth** (what you own less what you owe); the count of what needs a category moved into the list above.
- **Six months of money in and out** as a small chart (money in solid, money out striped, the month that isn't over marked with an asterisk and drawn lighter), with a link to the report.

Built for 0.4:

- **What needs doing** starts with the **low-balance warning**: one line for each account that cash flow warns about, earliest first ("Wallet cash may go below your cushion on Nov 22", with the projected balance, the cushion and the cause, and for a cash account that its warning is switched on), each linked to that account's cash flow. It follows the cash-flow view as it first opens (30 days, everyday spending on).
- Then **the emergency-fund gauge's line**, once the gauge has a number ("Emergency fund: 1.7 months of essentials", with the target or "No target set"), linked to the gauge. Home gains no new chart.

## Spending

Spending has seven tabs: Transactions, Accounts, Imports, Categories, Rules, Subscriptions and (Keep 0.3) Reports.

Built in 0.1:

- **Accounts:** checking, savings, credit card, cash, loan and other. Each has a name, a kind, an opening balance on a day you choose (as "I had" or "I owed", so you never type a minus sign), an optional bank and only the last four digits of the number. An account's page shows its balance today and on any day you choose, its money in and out this month, its bank files, and its transactions with the balance after each. Accounts are archived, never deleted while they hold transactions. An archived account leaves the lists and the pickers, and its transactions still count in every month they happened. Archiving one that still has a balance names the amount and asks for the day it closed (Keep 0.3): it counts in your totals up to that day.
- **Transactions:** add one by hand ("Money out" or "Money in" and a positive amount), edit it, or delete it after a confirm that shows the balance before and after. Every change is kept in the transaction's history: who, when, and what changed from what.
- **Transfers** between your own accounts: added as a linked pair, or marked on a transaction you imported. Keep looks in the other account for the same amount the other way within five days and offers the closest one, or adds the other side. A transfer moves both balances and never counts as money in or out. It can be unlinked.
- **The list:** every transaction, newest first, filtered by account, category, month and search (payee, the bank's text, memo or amount; capitals and accented letters match either way on every database). A transfer shows once with both accounts; filtered to one account, each side is its own row. Archived accounts' transactions are listed too, so a month's list adds up to its totals.
- **The month's money in and out,** and the same by category, with transfers left out and a refund lowering its own category.
- **Categories:** a starter set of 30 categories in 10 groups (Income, Home, Bills, Food and so on), each money in or money out. Add, rename and retire them; delete one only if it was never used, on a transaction or in a budget (an amount, a rollover or money moved; Keep 0.3); bring a retired one back.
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

Built for 0.3:

- **Reconciling an account against a statement:** from the account's page, **Reconcile**. Type the statement's end date and its closing balance as the statement prints it (for a card or a loan, what you owe as a plus amount: Keep turns it into its own minus and says so). When your last OFX or QFX import carried the bank's balance, Keep offers it as a link that fills the form; it is never filled in by itself, and it says it is the bank file's balance on its day, not a statement.
  - **The list** holds every transaction of the account not yet reconciled and dated on or before the end date, oldest first, as plain check boxes; **Save my ticks** keeps them, and the three figures above it (what the statement says, the ticked balance, and the difference) are worked out again. The ticked balance starts from the last statement's closing balance, or the account's opening balance for the first one.
  - **Finishing** needs a difference of exactly $0.00. The ticked transactions are then reconciled, with the statement's end date; what isn't ticked stays for the next statement.
  - **Help with a difference,** shown once everything but the last days is ticked (or on asking), in this order: rows whose amount is the difference (to tick, or ticked by mistake); two ticked rows with the same amount within five days, with **Delete the one I typed** when one was typed by hand; when the difference divides by 9, "two figures may be swapped", with the balance you typed (and the balance it may be) and the rows where two neighbouring digits swapped would close it; and rows not ticked in the statement's last five days, which may be on the next statement.
  - **What the statement has and Keep doesn't** (a fee, interest) can be typed on that screen and is added and ticked. Keep never adds a transaction by itself to make a statement match.
  - **An unfinished reconciliation** is kept: the account's page says so, with **Resume** and **Start again**, and Home lists it. One per account. The statement's date and balance can be typed again while it is open.
  - **Afterwards,** changing a reconciled transaction's amount, date or account, or deleting it, asks first ("Change it anyway" or "Keep it as reconciled"); a category, payee or memo changes freely. A change made anyway marks the statement **Changed since**, and the account's page says by how much it no longer adds up, with **Reconcile it again**. Undoing an import with reconciled rows marks it too.
  - **The account's page** lists the statements reconciled, newest first, with each one's closing balance and count, and the history of reconciling it. Every step (started, ticks saved, a transaction added, finished, started again, changed since) is in the history with who did it.
- **Export** (Spending › Transactions, **Export**): a CSV file of the transactions the list shows with its filters (account, category, month, search), or of every transaction; one row per split line (each with the transaction's id and the line's number, so the lines can be put back together) or one per transaction; also **budgets by month** (budgeted, carried in, spent, left) and **categories** (group, name, money in or out, rolls over, retired). The columns: Date, Account, Payee, Bank text, Category, Memo, Amount (a plain decimal with a minus for money out), Currency, Transfer account, Reconciled (the statement's date), Transaction id, Split line, Bank id. The file is UTF-8 with a byte-order mark and Windows line ends, so spreadsheets read it right, and a text cell that begins with =, +, -, @ or a tab is written with an apostrophe in front so a spreadsheet shows it as text and never runs it. A transfer is in both of its accounts.
- **Importing it back:** Keep recognizes its own export by its columns, so the mapped import reads it into one account at a time (the file's account is chosen), with its categories, its split lines put back together and its transfers offered. Tested with the fixture's October: the same transactions, money in, money out and spending by category.
- **Coming from another app:** the import page asks where the file comes from: your bank or card, **YNAB** (the register export), **Mint or Monarch** (the transactions export; one choice, told apart by their columns), or **QIF** (from Quicken and many banks; recognized by its name or what it holds). The columns are set for you, and a step before the review matches the file's categories to Keep's: suggested only when the name is the same (the last part after a ":"), the others chosen by you, starting at "Choose a category". A QIF file's split lines become a split transaction; its dates are month first unless you say day first, and Quicken's short form (9/15'25) is read too. A row the other app marks as a transfer comes in with no category, and the review offers to mark it as a transfer when one of your accounts has that name. A file that holds several accounts is imported one account at a time.
  - **What was tested:** these presets and the QIF reader were tested against small sample files written by hand to each format's published description (`tests/Support/HouseholdStatements/samples`), not against files exported from those apps. If yours looks different, import it as a bank's CSV and choose its columns one by one. A YNAB split, which its register export writes as separate rows, comes in as separate transactions.
- **Reports** (Spending › Reports, three reports as tabs; each with a date range from the month of your first transaction to this one, the last twelve months by default; the table behind the chart; its table as a CSV file, written as the export writes, formula-safe; and print rules, so the browser's own Print gives the table whole in ink on white; there is no Print button, because one would need a script):
  - **Spending by category:** months across, money-out categories down by group, with what needs a category and each month's total, which is Spending's money out for that month and the budget's. The chart is small multiples: one row of bars per group, each row on its own scale; the figures are in the table.
  - **Money in and out:** two bars a month, money in solid and money out striped, so they can be told apart without color, with the difference in the table. Transfers between your accounts are in neither.
  - **Net worth:** what you own less what you owe at each month end (today, for the month that isn't over), by Home's groups, as a line with a dot at each month end and the first and last values beside it, and in the table with the change from the month end before. Archived accounts count up to the day they closed.
  - The charts are drawn on the server as SVG, colored only from the theme; each has a title and a description for screen readers, and a figure on each bar or dot when you point at it. The month that isn't over has an asterisk and is drawn lighter.
  - Tested against the twelve-month fixture to the cent: every cell, total and month-end net worth, and each month's totals equal Spending's and the budget's.
- **Categorizing faster:** the import review has a category picker on each new row, starting at what a rule or the other app's category sets, or "Needs a category"; how many need one is shown as work to do, with **Show only those**; a category chosen there is yours, as if set by hand. The notice after an import has **Undo this import**. The transaction list's bulk bar sets a category, a payee and a memo on the ticked ones together (an empty field changes nothing) and counts "3 ticked"; the category filter's "Needs a category" says how many.
- **Subscriptions:** the payee Keep matches is under each name, and the notes (a price that went up, not seen yet, marked to review) are a column of plain text with a small mark.
- **Archiving and retiring** say what stays: an archived account's history stays in every past month (the budget, the reports and net worth don't change), and one with money on it is archived once settled, at a zero balance or on the day it closed; a category with transactions or a budget can't be deleted, and is retired instead.

Built for 0.4:

- **Attachments** on a transaction's page: receipts and other files kept with the transaction, PDF, JPEG, PNG or WebP, up to 10 MB each and ten per transaction. Each is listed with its type, size, the day it was added and by whom; a picture opens in the browser and a PDF is always downloaded, never shown in the page; **Remove** asks first. The type is read from the file itself, not from its name: a file whose name and contents disagree is refused and the page says what it really is, as are a file over 10 MB, an eleventh file and the same file twice on one transaction. Pictures are drawn again when added, turned the way the phone held them, so hidden data such as where a phone took them is not kept. Deleting a transaction, undoing an import or removing the sample household says how many files go with it. Every addition and removal is in the transaction's history. See [privacy](privacy.md).
- **A loan's or a card's page** shows its terms for the debt planner, its place in the plan you keep and next month's minimum, and offers **Update to the statement's balance** (see [how Keep works out the numbers](numbers.md#the-debt-planner)). A new starter category, Bills › Interest and fees, holds what that adds; an install made before it gets it the first time it is needed.
- **An account's page** says whether it is counted in cash flow, with its cushion.
- **Deleting an account** that a goal or a one-time expected item holds, or that is in a debt plan, is refused with the reason in words and what to do instead (archive it, or change the goal or item first).
- **A split transaction's delete page** lists each line's category and amount, where it used to say "Needs a category".

## Budget

Budget has two tabs: Month and Bills. Built for 0.2:

- **The month's budget:** an amount per money-out category, with group subtotals and a meter under each; what was spent, counted as Spending counts it; what is left; "Not budgeted" for spending in a category with no amount; and the money in you expect against what came in.
- **Setting a month up:** start from last month's amounts, the average of the last three months, or blank. A month you don't set copies the month before, so a budget is set once and carries on until you change it.
- **Rollover,** a switch per category: what is left, or overspent, carries into the next month, also through a month whose amount is $0.00 (Keep 0.3). Each category's page shows it month by month.
- **Envelope mode,** a household setting: "To assign" is the month's money in plus what wasn't assigned last month, less what is assigned; every category rolls over; overspending shows in red until money is moved to cover it, and each move is kept in the history.
- **Retired categories** keep their past budgets and drop out of new months. **Months before your first budget** show what you spent only.
- **Months you can open** (Keep 0.3): from the month of your first transaction to two years ahead. Another month, typed into the address, is "No such month".
- **Bills:** a month grid (a list on a phone) with each bill, subscription, paycheck and regular transfer on its day (a bill on the 31st is on a short month's last day, then on the 31st again; Keep 0.3), paid ones linked to the transaction that paid them, ones not seen yet marked (a payment that is deleted, or whose import is undone, is not seen yet again until it is back); and the next 30 days' totals.
- **Pace, near the limit and groups that fold** (Keep 0.3): in the current month a mark across every category's bar shows today's place in the month; a category with 90% or more of what's available spent, and not over, is amber with "$1.80 left" in words; over is red with "Over by". Each group is a disclosure, open by default, that folds to its line of Available (what was carried in included), Spent and Left; it works without a script. On a phone each category is two lines: its name and what's left, then the bar and "spent of available".
- **What repeats:** Keep looks through the last 25 months of your history for the same payee at about the same amount on a steady rhythm (every week, every two weeks, twice a month, monthly, every three months or every year), after three sightings (two for yearly), and proposes each one for you to confirm or dismiss; a dismissed one isn't offered again. You can add one by hand too, including a regular transfer such as a card's autopay.

Built for 0.4:

- **An end date** for a recurring item ("Ends on"): nothing is expected after it, on Bills or in cash flow.
- **Skip this one:** one expected date of an item can be skipped, and the skip undone, from Bills or from cash flow.
- **One-time expected items** on Bills: a date, an account, an amount and a name (and, if you want, a category or the other account of a transfer), such as a car registration. Cash flow counts each one until it is linked to the transaction that paid it.
- **A card's payment** can be added from cash flow: the Bills form opens with the card's due date and, for reference, a minimum from its terms when it has them; the amount is left for you to type.

## Plan

Plan has three tabs: Goals, Cash flow and Debt. Built for 0.4. Every figure on them is arithmetic, with the method written on the page; nothing on them is advice. See [how Keep works out the numbers](numbers.md) for every rule and rounding. Net worth over time is in Spending › Reports.

- **Goals:** savings goals, each with a target amount, an optional date, and its money in a whole account, earmarked inside an account, or recorded by hand. Each shows what it holds and the percentage, what it needs a month to reach its date (or that the date has passed), its pace over the last 3 complete months, saved at each month end as a chart with its sentence and its table, and its entries. An account holding less than its earmarks says so, and Keep never cuts an earmark for you. "Mark as reached" is offered once a goal holds its target, and never set by Keep.
- **The emergency-fund gauge,** at the top of Goals: how many months of essential spending the goal you mark as the emergency fund covers, drawn as a bar with the number in words. Essential spending is the money out in the categories you mark essential (a suggested set is offered; nothing is marked until you save) plus your recurring payments into loans, averaged over the last 6 complete months and shown as a table; or this month's budget; or a figure you type, marked "typed by you". The target is yours, in months or as an amount, with no default.
- **Cash flow:** the next 30 days (or 60 or 90, marked less certain) of the accounts you pay from, or all of them added up: your confirmed bills, income and transfers on their dates, an overdue one from the last 45 days assumed tomorrow (with "It was paid" and "Skip this one"), one-time expected items, and everyday spending from the last 90 days, spread evenly (switchable off). The low point, and **the low-balance warning**: the first day an account goes below its cushion ($0.00 unless you set one), with the cause. The warning is on for every kind of account but cash, which you can switch on. A card with no payment item is listed, with "Add its payment". As a chart with its sentence and table, and the days with something on them (or every day); a list of days on a phone.
- **Debt:** the debt planner. Each loan and card you owe money on gets its terms, typed once (the rate, worked monthly, daily or not at all; a promotional rate to a date; whether it can change; the minimum and the due day). A plan from a start date, the debts in it and an extra amount is worked out three ways side by side, snowball, avalanche and your own order (moved with Up and Down), with minimums only as a baseline: the months to debt-free, the month, the interest and the total paid, the total owed by month as a chart with its sentence and table, and the schedule month by month and debt by debt. **Keep this plan** tracks it each month once the month has ended: ahead or behind by balance, and paid against planned, with a missed payment and a card's new spending said in words. "Start again from today" keeps the old plan, read-only. Nothing on the page says which order to choose, and the page lists what the planner does not model.

## Taxes

Not in the navigation until it is built (Keep 0.3); its old address says it isn't built yet. Planned for a later version: deduction tracking and a year-end summary for your tax preparer. Anvil Keep organizes information. It is not tax advice and does not e-file. See [taxes](taxes.md).

## Settings

Built in 0.1, from the shared platform that Anvil Books also uses, and brought up to date with it for 0.3 and 0.4. General, Security, Household, Backups, Updates and Export are for the owner (the first account) only; Appearance and About are for everyone.

- **General** (for 0.3): the install's time zone, which decides what "today" and "this month" are: a new transaction's date, bills due today, the budget's month, Home's "today" and a report's month that isn't over. Setup proposes the browser's time zone. Your dates themselves never change. An install from before 0.3 stays on UTC until the owner chooses a zone.
- **Security** (for 0.4): the app lock, one setting for the whole install. Off unless the owner turns it on; with it on, after 5, 15 or 60 minutes without use the next page asks for your password again (each person unlocks with their own). You stay signed in; a form sent while locked is kept, not saved, and you are asked to send it again after unlocking (passwords and files in it are not kept); five wrong passwords in 15 minutes sign you out; and "Lock now" is in the account menu. Without JavaScript the page already on screen stays visible until the next click, which finds the lock. The desktop app does not sign you in by itself, but it stays signed in for up to two hours without use, even when its window is closed and opened again, so the lock is what protects a screen left unattended there.
- **Appearance:** light, dark or follow the device; the eight themes (Glacier by default), the dark-only Terminal and Hearth, Custom, and Follow Omarchy on a Linux desktop; heading and body fonts; and, for the owner, one look for everyone.
- **Household:** the household's name (shown at the top of Home), an optional address, a logo and an accent color.
- **Backups:** encrypted backups with a key file or a passphrase, made every day and whenever you ask, checked after they are made, kept by a retention rule, and restored on a new install's setup page. From 0.4 they carry the attachments too. See [backup and restore](backup-restore.md).
- **Export:** everything in the install as one file, attachments included (from 0.4), to bring into another install of the same version.
- **Updates:** installing a newer desktop version from an update package you downloaded.
- **About** (for 0.3): the version, the license, a link to the source code, the main third-party parts with their licenses (and every one in the notices file a release carries), and, for the owner, the data folder and the program folder.
- **Sign-in, setup and the sidebar:** the sign-in and setup forms beside a panel with Keep's icon and its one line (a compact header above the form on a phone); for people who manage backups, a quiet line in the sidebar that says when the last backup was made, or that one failed or is overdue, with a link to Backups.
- **Setup:** a setup wizard (with a setup code) that asks where the data is kept, makes the owner's account, asks the household's name, its time zone and the install's one currency.
- **On a phone** (for 0.3): the theme, the mode and signing out fold into one "Theme and account" menu beside the name, so the page's links stay in sight.

## Across the whole app

- It works on a phone as well as on a computer: the screens were checked at 1280 and 390 pixels wide. From 0.2, a browser test (`npm run test:browser`) opens every page in the themes, light and dark, at 320 to 1280 pixels, and checks it with axe-core's WCAG 2.2 AA rules, the focus indicator and the layout.
- Empty pages show a small engraved drawing in the theme's quiet ink, above what to do next.
- All math is done in code, with exact decimal numbers; money is stored in whole cents.
- A strict Content Security Policy: no inline script or style, nothing from another site.
- Printing (for 0.3): a page printed from any theme, light or dark, is dark ink on white paper, without the navigation and the buttons, with one line at the top saying whose page it is and the day it was printed; a report adds its name and dates, and its chart prints in ink.
- Five themes have new accents (for 0.3), set apart from their warning and status colors: Lagoon sea blue, Saffron indigo, Clay deep teal, Volt in light mode black with lime text, and Fern spruce.
- One tag style (for 0.3): every tag, such as "Rolls over", "Typed by you", "Sample data" or "By rule", is in sentence case, with the words shown as they are written; small capitals are left for labels and table headings.
- No telemetry, no ads and no paywall. See [privacy](privacy.md).

See also: [documentation index](README.md), [taxes](taxes.md), [FAQ](faq.md).

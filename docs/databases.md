# Databases

Status: built in 0.1, a pre-release. Keep's tables, the code that works with them and the screens on top of them exist. The tables and their code have been tested on SQLite, MySQL 8.0 and MariaDB 11.8 (October 25, 2026, on a developer's computer). The whole suite, with the screens and the shared platform (261 tests), passed on all three on the same computer the same day. CI (`.github/workflows/ci.yml`) runs it on all three, and passed on GitHub at `ad6abf3` (October 27, 2026). Keep 0.6's tables (built in this repository, not released) passed on all three in a run started by hand on GitHub on December 22, 2026, at `66497d4` (992 tests on each of MySQL 8.0 and MariaDB 11.8, with PHP 8.3 and 8.4), and again the same day at `a771323` (1,052 tests on each).

Anvil Keep runs on three databases. SQLite is the default: it is a single file in the data folder and needs no server, and it suits one person or one household on one machine. MySQL 8 and MariaDB 11.8 are database servers, for people who self-host on a server, especially when several people share one install. The setup wizard asks which one to use (the desktop app always uses SQLite). Other databases are not supported.

## Keep a SQLite database on the computer's own disk

**Do not keep the data folder on a network drive, or in a folder that a sync program copies** (OneDrive, Dropbox, Google Drive, iCloud Drive, Nextcloud, Syncthing and the like). SQLite relies on the disk to lock the file while it is written. A network drive often does not keep those locks, and a sync program copies the file while it is half written, or puts an older copy back over a newer one. Either can damage your data.

- To have your finances on another computer or in the cloud, copy the **backups** there: they are encrypted, and each is one finished file (see [backup and restore](backup-restore.md)).
- Every SQLite connection waits up to five seconds for another writer instead of failing at once. On the computer's own disk it uses write-ahead logging, which keeps two extra files beside the database while the app runs (`-wal` and `-shm`); a backup and an export read through the database, so they are complete either way. `ANVIL_SQLITE_WAL` decides it by hand (see [configuration](configuration.md#settings-in-the-environment)).
- When it starts, the desktop launcher warns when the data folder is on a network drive or in a sync program's folder. Settings › About shows the owner where the data folder is.

## Two people saving at the same moment

One save waits for the other, then reads what it wrote, on all three databases:

- **SQLite** has one write lock for the whole file, and a save takes it when it begins. The next one waits up to five seconds. On PHP 8.4 and later Laravel does this; on PHP 8.3 the app's own SQLite connection does. The PHP 8.3 way has not yet been seen to work on PHP 8.3 itself.
- **MySQL and MariaDB** (from Keep 0.6): a save that reads before it writes begins by locking one row, the first person's in `users`, without changing it, and the next such save waits there, for as long as the server allows (`innodb_lock_wait_timeout`, normally 50 seconds). Opening a page to read it doesn't wait; the preview of an investment change does, because it makes the change and undoes it. MariaDB's `innodb_snapshot_isolation` can stay on, as it is by default from 11.6.2. The tests that show this with two processes (`TwoWritersTest`) passed on MySQL 8.0 and on MariaDB 11.8 in a run started by hand on GitHub on December 22, 2026, at `66497d4`: 15 cases on each. Two cases added after that commit (a cushion saved twice, a transaction linked to two one-time items) passed on both, with the other 15, in a second run that day at `a771323`.

The small saves wait too, such as renaming a category, turning a rule on or off, a price typed by hand, the budget's amounts, rollover and mode (one save for the whole form), a bill cancelled, skipped or marked as paid, a one-time item linked to what paid it, a goal's status, an account's cushion in Cash flow, a tax document's details or file, and retiring a tax tag. So all of these also wait behind a long import. What a save depends on is looked at after the wait, not only when the page was opened: whether an account is empty before it is deleted, whether a transaction or an investment's cash has been reconciled (Keep then asks, as it does otherwise), which rows of an activity file are in Keep already, what is owed when a debt plan starts, whether a transaction already pays another bill or one-time item, and whether a document's row has been given another file.

What still does not wait:

- A save that only adds something new: a transaction or a transfer, an account, a category or a group of them, a security, a goal and its entries, a one-time item, money moved between envelopes, an attached file, a tax payment or a gift not in money. It writes over nobody's work. Two people adding the same thing at the same moment add it twice, two categories of one name for instance: no key in the database stands against it, so neither is refused. The same file added twice at once is stored once, and both rows use it.
- The choice on Spending › Imports to tidy payees, and what a file's columns mean and what a positions file last showed, remembered for the next file: the last one saved counts.
- Renaming or deleting a group of categories, which no page does yet.
- What Keep does by itself: adding the first categories and tax tags, looking for bills again after a save, and checking and tidying the vault's files.

On MariaDB a save that has just read a row one of these changes can still be refused.

When a save can't take its turn, because the server's wait ran out (error 1205), each save waited for the other (1213) or MariaDB refused it (1020), it is undone and the person sees a page that says so: "Another save was under way at the same moment, so this one was stopped. Nothing was saved. Go back and do it again." It is sent with status 409 and no `Retry-After`; Keep tries nothing again by itself, and the log has the error as before. If the same request had already saved something, or for any other database error, the page is the usual "Something went wrong".

## Keep's tables

The same migrations (the scripts that build the database layout, in `database/migrations/`) build these tables on all three databases:

| Table | What it holds |
|---|---|
| `accounts` | Your accounts: name, kind (checking, savings, credit card, cash, loan or other; from Keep 0.5 also brokerage, retirement, crypto exchange or crypto wallet), the opening balance and its date, the bank, the last four digits, whether it is archived, and (Keep 0.3) the day an archived one closed. From Keep 0.7 it also has whose the account is: no one named is Shared, otherwise one person. |
| `account_ofx_ids` | The bank ids an OFX or QFX file names an account by, remembered for one of your accounts. The bank's account number is kept only as a hash. |
| `category_groups`, `categories` | Categories in one level of groups. Each category is money in or money out, and can be retired. |
| `transactions` | Each transaction: account, date, amount, payee, the bank's own text, memo, category, the other side of a transfer, and where it came from (typed, imported, or added by Keep as the other side of a transfer). |
| `imports`, `import_statements`, `import_rows` | Every file you import, each account in it, and what happened to every row: added, a possible duplicate skipped or kept, already in Keep, matched with one you typed (Keep 0.3), before the opening date, or not read, with the reason. An import also keeps the name of the waiting file it came from, which the database takes once, so a review submitted twice imports once. |
| `csv_mappings` | The CSV columns saved for each account. |
| `remembered_deletions` | Imported transactions you deleted, so a later import shows them as possible duplicates instead of bringing them back silently. |
| `activity_history` | Every add, edit, delete, import and undo, with what changed from what. |
| `transaction_splits` | Keep 0.2: the lines of a split transaction, each with a category (or none yet), a signed amount and a memo; they add up exactly to the transaction. |
| `rules` | Keep 0.2: rules that learn, in order: what each looks for (the bank's text or the tidy payee; the account, money in or out, an amount or a range) and what it sets (the payee, the category, or a transfer). The `transactions` table also records who set each payee and category (the bank, tidy names, a rule or you) and the rule that did. |
| `budget_amounts`, `budget_rollovers`, `budget_moves` | Keep 0.2: each category's budget from a month on (a month you don't set copies the month before), the categories that roll over, and envelope mode's moves. |
| `recurring_items`, `recurring_occurrences`, `recurring_dismissals` | Keep 0.2: bills, subscriptions, income and regular transfers that repeat, the transaction that paid each expected date, and the proposals you dismissed. Keep 0.3 adds each item's day of the month, so a short month doesn't move it for good. |
| `keep_settings` | Keep 0.2: the household's own settings that travel with its finances: how it budgets (amounts or envelopes) and whether imported payees are tidied. |
| `sample_rows` | Keep 0.2: every row the sample household added, so removing it deletes exactly that. |
| `reconciliations` | Keep 0.3: each statement reconciled, or being reconciled, for an account: its end date and closing balance (a card's amount owed as a minus), whether it is open or finished, when it was started and finished, and when a reconciled transaction on it changed since. The `transactions` table records the statement each transaction is ticked on, and once that statement is finished, its date. One unfinished reconciliation per account is a rule of the application code. |
| `goals`, `goal_entries` | Keep 0.4: savings goals (a target amount or, for the emergency fund, a number of months; an optional date; the money in a whole account, earmarked inside an account, or recorded by hand), and the dated amounts set aside or taken back, each optionally naming the transfer that moved it. |
| `debt_terms` | Keep 0.4: a loan's or a card's terms, typed once: the rate (in thousandths of a percent, so 22.99% is `22990`), how interest is worked (monthly, daily or none), a promotional rate and its last day, whether the rate can change, the minimum payment and the due day. |
| `debt_plans`, `debt_plan_debts` | Keep 0.4: each debt payoff plan (its start date, order, extra amount and the monthly amount fixed at its start; active or kept read-only), and each debt in it with its place in the order, its balance at the start and a copy of its terms then, so a plan's schedule never changes afterwards. The schedules themselves are worked out each time, never stored. |
| `planned_items` | Keep 0.4: one-time expected items for cash flow (a date, an account, an amount, a name, optionally a category or the other account of a transfer), and the transaction that paid each one. |
| `attachments` | Keep 0.4: the files attached to a transaction: the name it was given, its type, size and SHA-256 (of the file as added), and who added it. From Keep 0.6 the file is in the vault, encrypted (`stored_file_id`); an attachment from 0.4 is in the data folder, named by its hash, until the upgrade encrypts it. |
| `securities`, `security_prices` | Keep 0.5: the securities and coins you hold, by your own symbol (a name, a type, and how many decimal places its quantities have, up to 18), and their prices by date (up to 12 decimal places), typed or read from a file. |
| `investment_activities` | Keep 0.5: everything that happens in an investment account: buys, sales, dividends and reinvestments, interest, fees, splits, cash in lieu, symbol changes, transfers between your own accounts, received coins, coin-for-coin trades and opening positions, each with what its kind needs, the cash transaction it made, and the file and line it came from. |
| `lot_picks`, `holding_methods` | Keep 0.5: the lots you chose for a sale, and each security's lot method in an account (first in, first out unless set; chosen lots; average cost for funds). |
| `lots`, `sale_pieces` | Keep 0.5, worked out: every lot of a security in an account (where it came from, its date, its quantity and basis then and still open) and every piece of a sale (its quantity, its share of the proceeds, its basis, the dates and short or long term). Keep writes them again from the activity whenever the activity changes; they are kept, and carried in backups, so nothing has to be worked out again after a restore. |
| `investment_mappings` | Keep 0.5: how each investment account's activity file is read (its columns, its actions, the sign and date format). |
| `tax_tags` | Keep 0.6: your tax tags: a name, a purpose (medical, charitable giving, withholding, estimated payment or other), a note, their order, and when one was retired. |
| `tax_tag_links` | Keep 0.6: a tag on a transaction or on one line of a split transaction, with what added it (you, a rule or a category, and which), and the tax year it was moved to with the reason, when it was moved. |
| `tax_tag_dismissals` | Keep 0.6: a tag you took off a transaction or a line, so that no rule or category adds it there again. |
| `tax_payments`, `tax_targets` | Keep 0.6: tax payments and withholding recorded for a tax year (to whom, the kind, the period, the dates and amount, the transaction or line it was paid by, or a figure from a year-end statement), and a year's target per payee. A period copied from the year before has no amount and no date paid until it is recorded (step 8's migration allows both empty). Taxes › Payments shows them. |
| `tax_manual_items` | Keep 0.6: an item typed by hand for a tax year under a tag, not in any account (a gift of goods, say): its date, recipient, description and amount (the value the person states). Taxes › Year › Charitable giving lists and edits them. |
| `vault_keys`, `stored_files` | Keep 0.6: the vault (see [Security model](security-model.md)). Each vault key, kept only wrapped (encrypted) under a key made from this install's application key or, with the documents passphrase on (Keep 0.7), under the passphrase and the recovery key, with the passphrase's salt and cost and the public half used to add files while locked; and each encrypted file: its name (the SHA-256 of its encrypted bytes), the SHA-256 and size of the file inside, its own file key wrapped by a vault key (or, in `sealed_while_locked`, when it was added while the vault was locked and not settled yet), the stream's header, and the cipher. No vault key or file key is stored in the clear; the application key they depend on is `APP_KEY` or, by default, `app.key` in the data folder (see [Security model](security-model.md#the-vault)). |
| `tax_documents`, `tax_document_links` | Keep 0.6: the documents of a tax year (a title, kind, who it is from, when it came, a note, its file in the vault or none yet, and when it was removed), and what each supports: a tag, a transaction or a line. A payment (`tax_payments.tax_document_id`) and a gift not in money (`tax_manual_items.tax_document_id`) can name one too. |
| `tax_packages` | Keep 0.6: each year-end package made: the tax year, when, by whom, its sections, whether the documents were in it, the SHA-256 of its manifest, and what each of its rows said, so the year can say what changed since. The ZIP itself is not kept. |
| `household_people` | Keep 0.7: a row for each person of the household but the owner, who is the first row of `users`: their role (member or viewer), whether they are turned off or removed, when their one-time code runs out, whether they still have to choose a password, and who added them. The code itself is kept only as the hash in `users`. |
| `anvil_schema_fingerprint` | The shared platform's own: the schema fingerprint recorded after every migration run (below). |

Keep 0.4 also adds columns to four tables: `categories.essential` (counted in the emergency-fund gauge), `accounts.in_cash_flow`, `accounts.cushion_minor` and `accounts.low_balance_warning` (cash flow and its low-balance warning; an empty `in_cash_flow` or `low_balance_warning` follows the account's kind), `recurring_items.ends_on` (no occurrences after it) and `recurring_occurrences.skipped_at` (one occurrence skipped).

Keep 0.5 adds `accounts.tax_advantaged` (an account whose sales are left out of the capital-gains summary) and `transactions.investment_activity_id` (the mark on the cash of a buy, a sale, a reinvestment or cash in lieu). That mark is not a foreign key, because the activity already names its cash transaction and two tables that point at each other could not be exported or imported.

Keep 0.6 adds `categories.suggested_tax_tag_id` (the tag a category suggests for its new transactions) and `rules.tax_tag_id` (the tag a rule adds).

Quantities and prices are stored as text in plain decimal form ("0.12345678"), because SQLite has no exact decimal column; they are never added up, compared or sorted in SQL. All their arithmetic is exact decimals in the code (brick/math), and `php scripts/check-quantities.php` fails on SQL arithmetic over a quantity or price column (see [scripts](../scripts/README.md#the-quantities-check)).

The `users` table (the people who sign in) and Laravel's own tables (sessions, cache, jobs) come from the framework and the shared platform.

Money is stored as a whole number of cents (the smallest unit of the install's one currency), in columns whose names end in `_minor`, so every database stores and adds it exactly. The code does all money math with exact decimals (brick/math). No column holds a floating-point number.

## Migrations

- Migrations use Laravel's schema builder only. They contain no raw SQL and do not behave differently per database. A test (`tests/Feature/Database/SchemaTest.php`) fails if one does, or if a migration declares a decimal or floating-point column.
- Rules about the data, such as "a transfer takes no category" or "a transaction is dated after its account's opening date", are in the application code, and tested.

## Schema fingerprint

The schema fingerprint is a check that the database has the layout the application expects. It describes every table (columns with their kind of type, whether they can be empty and their default; the primary key; the unique and plain indexes; the foreign keys) in a form that reads the same on SQLite, MySQL and MariaDB, and takes a SHA-256 hash of it. It is the shared platform's (`packages/core/src/SchemaFingerprint.php`, where the rules that make the three engines agree are written), the same as Anvil Books uses. After every `php artisan migrate` the live fingerprint is recorded in the `anvil_schema_fingerprint` table.

`database/schema-fingerprint.json` holds the expected description and hash. The test suite migrates a fresh database on whichever engine it runs on and compares it with that file, so a change nobody wrote down, or a layout that differs on one engine, fails the suite.

| Command | What it does |
|---|---|
| `php artisan anvil:schema:fingerprint` | Prints the fingerprint of the live database. |
| `php artisan anvil:schema:fingerprint --check` | Compares the live database with the committed file, and lists what differs. |
| `php artisan anvil:schema:fingerprint --write` | Rewrites the committed file from a fresh migrate on a scratch SQLite database in memory. Run it, and commit the file, whenever you change a migration on purpose. |

Keep's own copy of this check (`keep:schema:fingerprint`) was replaced by the shared one in 0.1. The two describe the same 19 tables; the shared one writes foreign keys in another form, so the committed file was rewritten once, and its hash changed from `3d6dffbf…c6ca` to `f5c14ab3…b546` with no change to any table.

## Guard packs

`database/guards/mysql/` and `database/guards/mariadb/` are for optional, engine-only safeguards (triggers and checks) applied on purpose with `php artisan anvil:guards:apply`. Keep has none yet; the folders say so.

## Running the tests on each database

The test suite runs on SQLite in memory by default. Set `ANVIL_TEST_DB` in the shell (not in `.env`) to choose another engine:

| Variable | Meaning |
|---|---|
| `ANVIL_TEST_DB` | `sqlite` (the default), `mysql` or `mariadb` |
| `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` | Required for `mysql` and `mariadb` |
| `DB_PORT`, `DB_PASSWORD` | Optional |
| `ANVIL_TEST_DB_ALLOW_WIPE` | Set to `1` to allow the tests to empty a database whose name does not contain `test` |

Tests that need the tables run `migrate:fresh` before each test, which **drops every table** in `DB_DATABASE` on MySQL and MariaDB. For that reason they refuse to run unless the database name contains `test` or `ANVIL_TEST_DB_ALLOW_WIPE=1` is set. Use an empty database made only for testing.

See also: [install/home-server.md](install/home-server.md), [backup and restore](backup-restore.md), [architecture](architecture.md).

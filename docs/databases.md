# Databases

Status: partly built. Keep's tables exist, with the code that works with them, and the test suite passes on SQLite. The MySQL 8.0 and MariaDB 11.8 runs of the new tables have not been done yet. There are no screens for them yet.

Anvil Keep is planned to run on three databases. SQLite is the default: it is a single file on your computer and needs no server, and it suits one person or one household on one machine. MySQL 8 and MariaDB 11.8 are database servers, for people who self-host on a server, especially when several people share one install. Other databases are not part of the plan for the first full release.

## Keep's tables

The same migrations (the scripts that build the database layout, in `database/migrations/`) build these tables on all three databases:

| Table | What it holds |
|---|---|
| `accounts` | Your accounts: name, kind (checking, savings, credit card, cash, loan or other), the opening balance and its date, the bank, the last four digits, and whether it is archived. |
| `account_ofx_ids` | The bank ids an OFX or QFX file names an account by, remembered for one of your accounts. The bank's account number is kept only as a hash. |
| `category_groups`, `categories` | Categories in one level of groups. Each category is money in or money out, and can be retired. |
| `transactions` | Each transaction: account, date, amount, payee, the bank's own text, memo, category, the other side of a transfer, and where it came from (typed, imported, or added by Keep as the other side of a transfer). |
| `imports`, `import_statements`, `import_rows` | Every file you import, each account in it, and what happened to every row: added, a possible duplicate skipped or kept, already in Keep, before the opening date, or not read, with the reason. |
| `csv_mappings` | The CSV columns saved for each account. |
| `remembered_deletions` | Imported transactions you deleted, so a later import shows them as possible duplicates instead of bringing them back silently. |
| `activity_history` | Every add, edit, delete, import and undo, with what changed from what. |

Money is stored as a whole number of cents (the smallest unit of the install's one currency), in columns whose names end in `_minor`, so every database stores and adds it exactly. The code does all money math with exact decimals (brick/math). No column holds a floating-point number.

## Migrations

- Migrations use Laravel's schema builder only. They contain no raw SQL and do not behave differently per database. A test (`tests/Feature/Database/SchemaTest.php`) fails if one does, or if a migration declares a decimal or floating-point column.
- Rules about the data, such as "a transfer takes no category" or "a transaction is dated after its account's opening date", are in the application code, and tested.

## Schema fingerprint

The schema fingerprint is a check that the database has the layout the application expects. It describes every table (columns with their kind of type, whether they can be empty and their default; the primary key; the unique and plain indexes; the foreign keys) in a form that reads the same on SQLite, MySQL and MariaDB, and takes a SHA-256 hash of it. The rules that make the three agree are written at the top of `app/Database/SchemaFingerprint.php`.

`database/schema-fingerprint.json` holds the expected description and hash. The test suite migrates a fresh database on whichever engine it runs on and compares it with that file, so a change nobody wrote down, or a layout that differs on one engine, fails the suite.

| Command | What it does |
|---|---|
| `php artisan keep:schema:fingerprint` | Prints the fingerprint of the live database. |
| `php artisan keep:schema:fingerprint --check` | Compares the live database with the committed file, and lists what differs. |
| `php artisan keep:schema:fingerprint --write` | Rewrites the committed file from a fresh migrate on a scratch SQLite database in memory. Run it, and commit the file, whenever you change a migration on purpose. |

Keep has its own copy of this check until the shared platform is brought into Keep from the shared packages.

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

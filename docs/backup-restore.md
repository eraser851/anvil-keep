# Backup and restore

Status: built in 0.1, from the shared platform that Anvil Books also uses. Tested in Keep's suite on SQLite, MySQL 8.0 and MariaDB 11.8, and by the backup and restore drill of Keep's desktop trial, which passed on GitHub on `aefc9db` (October 26–27, 2026) in its Linux folder, Linux embedded and Windows jobs.

Anvil Keep's backups, export and import are the shared platform's (`packages/platform`), the same code as Anvil Books', with Keep's own tables in them. Every table of Keep's travels: accounts, categories, transactions, imports and every row of each file, the saved CSV columns, the remembered OFX ids and deletions, and the activity history (`product.json` leaves none out), and from 0.4 the goals, debt terms and plans, one-time expected items and the attachments' records; from 0.5 the securities, prices, investment activity, chosen lots, lot methods and activity-file mappings, and the worked-out lots and sale pieces, so a restore needs no rebuild. The people who sign in travel too, with their password hashes. The database settings and password never do.

**Attachments travel too** (built for 0.4, not released). The files kept with transactions are in the data folder's `attachments` folder, each named by its SHA-256, and every backup and export carries every one of them (the export format's version 2, which lists them in its manifest). Each file is checked against its hash when it goes in, when the archive is opened and again as it is written back; a mismatch is refused with nothing changed. The 10 MB limit is for new files only, so a file already kept always goes into a backup and always comes back. Keep's suite exports and backs up a household with three receipts and gets them back byte for byte (`tests/Feature/Platform/BackupAndExportTest.php`, on SQLite on a developer's computer). As before, a backup or an export goes back only into a new install of the same version.

## Encrypted backups

- **Settings › Backups** (for the owner only) makes a backup now, creates a key file, downloads a backup, and shows the last ones.
- **The key.** A backup is encrypted. The simplest key is a key file made on the Backups page (`backup.key` in the data folder); a passphrase can be set in the environment instead (`ANVIL_BACKUP_PASSPHRASE`, `ANVIL_BACKUP_PASSPHRASE_FILE` or `ANVIL_BACKUP_KEY_FILE`; see `.env.example`). Without a key no backup is made, and Home tells the owner so. **Keep a copy of the key somewhere other than the computer:** a backup cannot be opened without it, by anyone.
- **Every day,** at 02:30 by default, when the scheduler runs (a cron line running `php artisan schedule:run` every minute on a server; the desktop app runs its own). A computer that was off at that time makes up the missed backup later the same day.
- **Checked and kept.** Each new backup is opened again and checked before it is kept, and old ones are removed by a retention rule (7 daily, 4 weekly, 12 monthly by default). The newest is always kept.
- From the command line: `php artisan anvil:backup`, `anvil:backup:verify`, `anvil:backup:key` and `anvil:backup:prune`.

## Restore

A backup is restored into a new, empty install of the same version, never over your data. On the new install's setup pages, after choosing the database, follow "restore it" on the account step and give the backup file and the key file or passphrase; or run `php artisan anvil:backup:restore FILE --key-file=KEY`. Then sign in with an account from the install the backup came from. With investments, `php artisan keep:lots:verify` then works the lots and sale pieces out again from the activity and compares them with what was restored, changing nothing (Keep's suite runs it after a restore and after an export is imported; the desktop trial's drill does not run it yet).

## Export and import

**Settings › Export** downloads everything in the install as one ZIP file (`anvil-keep-export-….zip`); `php artisan anvil:export` does the same. It is not encrypted, and it holds the password hashes, so keep it private. A new install of the same version brings it in on its setup pages ("import it" on the account step) or with `php artisan anvil:import FILE`. An import goes only into an empty database and refuses a file from another version or another product.

## Transfers

A transfer is two transactions that each name the other. The shared importer puts a table that points at itself back parent rows first, and rows that point at each other go in with those links empty, then get them back once both are in, so a backup or an export with transfers comes back whole. (Before the shared packages were synced at Books' `5183fa2`, such a file was refused.) Keep's suite checks it: `tests/Feature/Platform/BackupAndExportTest.php` exports the mockups' household, transfers included, imports it into an empty install, and compares every row.

See also: [upgrading](upgrade.md), [databases](databases.md), [privacy](privacy.md), [security model](security-model.md).

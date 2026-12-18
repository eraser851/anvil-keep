# Upgrading

Status: the updater is the shared platform's (`packages/platform`), built and tested in Anvil Books. For Keep it was tried by Keep's desktop trial on GitHub on `aefc9db` (October 26–27, 2026), in the Linux folder and Windows jobs: a newer version installed through Settings › Updates kept the data, the sign-in and the keys, and a version whose migration fails put the old version and the data back. No update package for Keep has been published.

How it works in the desktop app: a newer version comes as an update package, the same ZIP as the portable package (`anvil-keep-<version>-windows-x86_64.zip` or `…-linux-x86_64.zip`). **Settings › Updates** (for the owner) checks the package's signature and every file in it, then the app stops, makes a backup of your finances, puts the new version in place, runs its database changes (migrations) and starts again. The old program folder is kept beside the new one, and if the new version does not work, the old version and your finances are put back by themselves. The launchers also take a package (`launcher.ps1 -Update <package>.zip` on Windows). A package must be signed with a key the installed version trusts (`resources/update/trusted-keys.txt`); a copy built from the repository trusts none, so it cannot install any update.

Because the updater makes a backup first and restores it if the update fails, a failed update brings your finances back from that backup, transfers included ([backup and restore](backup-restore.md#transfers)).

Checking for updates is always something you start: the app never contacts anyone by itself. On a server or a checkout, upgrading is `git pull` (or a new copy of the files), `composer install --no-dev`, `npm ci && npm run build` and `php artisan migrate`.

## Upgrading to 0.6

0.6 is built in this repository and not released, and is so far tested on SQLite and MariaDB, not yet on MySQL. Moving to it changes how the files attached to transactions are kept, so:

- **Make a backup first,** and keep a copy of its key somewhere other than the computer. The desktop updater makes one by itself before it changes anything; on a server or a checkout, run `php artisan anvil:backup` before `php artisan migrate`.
- **The files attached to transactions are encrypted into the vault** (see [Security model](security-model.md#the-vault)) as soon as 0.6's database changes have run: in the desktop app as part of the update, and on a server or a checkout right after `php artisan migrate`. One file at a time, each is encrypted to a new file and opened again to check that it matches before its plain copy is removed.
- **It can stop and carry on.** If it is interrupted (the computer turned off, say), the next run carries on where it was, and no file is lost. It runs again every hour while any file is left, when the scheduler runs (a server's cron line; the desktop app runs its own), and `php artisan keep:vault:upgrade` runs it by hand and says how many are left.
- **While it runs,** Taxes › Documents says how many files are left to encrypt, and attachments keep opening on their transactions' pages from where they were.
- **A backup made by 0.4 or 0.5 can't be restored directly into 0.6.** A backup goes back only into a new install of the same version: restore it into the version that made it, then upgrade, and its attachments are encrypted then.
- **Backups made by 0.6 carry the vault key,** inside the backup's own encryption, so a restore into a new install opens every document; anyone with a backup and its key file or passphrase can open them, so keep the two apart. **Exports don't carry the vault key,** and **neither carries the application key** (`app.key`). See [backup and restore](backup-restore.md).

See also: [backup and restore](backup-restore.md), [databases](databases.md), [release process](release-process.md).

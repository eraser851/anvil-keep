# Upgrading

Status: the updater is the shared platform's (`packages/platform`), built and tested in Anvil Books. For Keep it was tried by Keep's desktop trial on GitHub on `aefc9db` (October 26–27, 2026), in the Linux folder and Windows jobs: a newer version installed through Settings › Updates kept the data, the sign-in and the keys, and a version whose migration fails put the old version and the data back. No update package for Keep has been published.

How it works in the desktop app: a newer version comes as an update package, the same ZIP as the portable package (`anvil-keep-<version>-windows-x86_64.zip` or `…-linux-x86_64.zip`). **Settings › Updates** (for the owner) checks the package's signature and every file in it, then the app stops, makes a backup of your finances, puts the new version in place, runs its database changes (migrations) and starts again. The old program folder is kept beside the new one, and if the new version does not work, the old version and your finances are put back by themselves. The launchers also take a package (`launcher.ps1 -Update <package>.zip` on Windows). A package must be signed with a key the installed version trusts (`resources/update/trusted-keys.txt`); a copy built from the repository trusts none, so it cannot install any update.

Because the updater makes a backup first and restores it if the update fails, a failed update brings your finances back from that backup, transfers included ([backup and restore](backup-restore.md#transfers)).

Checking for updates is always something you start: the app never contacts anyone by itself. On a server or a checkout, upgrading is `git pull` (or a new copy of the files), `composer install --no-dev`, `npm ci && npm run build` and `php artisan migrate`.

See also: [backup and restore](backup-restore.md), [databases](databases.md), [release process](release-process.md).

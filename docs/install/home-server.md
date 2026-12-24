# Install on a home server or web host

Status: works from a checkout of the repository; no release ZIP exists yet. Tested by Keep's suite, not on a real server.

Anvil Keep is a Laravel application, so a server that runs PHP 8.3 or newer can run it from a copy of the repository:

1. `composer install --no-dev --optimize-autoloader`, then `npm ci && npm run build` (or copy `public/build` from a computer that has Node.js).
2. Point the site's document root (the folder the web server shows to visitors) at the `public/` folder, and keep the data folder outside it (`storage/app` by default, or `ANVIL_DATA_DIR`).
3. Run `php artisan anvil:setup-code` and open the site: the setup pages ask for the setup code, then where the data is kept (SQLite, MySQL 8 or MariaDB 11.8), your account, your household's name and your currency. Instead of a new account you can bring in an export or restore a backup from another install of the same version.
4. Add the scheduler to cron, so the daily backup is made: `* * * * * php /path/to/anvil-keep/artisan schedule:run`.

Because this is your financial data, keep the server private: reach it only from your home network or over a private connection, and use HTTPS if you reach it from outside.

## A household on one home server

Built for 0.7, in this repository and not released. Several people can use one install, each from their own computer or phone, in a browser. (The desktop app answers only on the computer it runs on, so it can't be shared this way.)

1. Set the install up yourself: the account made at setup is the owner's, and there is one owner.
2. In **Settings › People**, add each person with a sign-in name and a role, and give them the one-time code yourself. Keep sends no email. The code works once, for 48 hours.
3. Each person opens the site's address, signs in with their name and the code, and chooses their own password.

Good to know:

- **The database:** with several people, MySQL or MariaDB is the better choice. SQLite works too; one save waits for the other (see [databases](../databases.md#two-people-saving-at-the-same-moment)).
- **The address:** use HTTPS, even at home if you can: without it, passwords and the documents passphrase cross your network readable. Behind a reverse proxy, set `ANVIL_HOST` and `ANVIL_TRUSTED_PROXIES` (see [configuration](../configuration.md#settings-in-the-environment)). Without the second, everyone seems to come from the proxy's address, and wrong passwords and passphrases are counted by address as well as by person.
- **Shared computers:** turn on the app lock in Settings › Security, and sign out when done.
- **The documents passphrase:** there is one for the household. The owner and members each unlock the vault in their own session, so one person unlocking it doesn't unlock it for the others. Each try takes 256 MiB of the server's memory for a moment, one at a time. On MySQL and MariaDB, Keep can't promise that the server's own files forget how the vault's key was sealed before (see [security model](../security-model.md#the-documents-passphrase)).
- **Whoever runs the server** can read the database, and can change Keep itself, whatever their role in Keep.

What each person may do is in [households](../households.md).

Planned: a release ZIP to upload, and updating from inside the app on a server (today only the desktop app installs updates).

See also: [documentation index](../README.md), [databases](../databases.md), [upgrading](../upgrade.md), [households](../households.md), [security model](../security-model.md).

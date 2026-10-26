# Install on a home server or web host

Status: works from a checkout of the repository; no release ZIP exists yet. Tested by Keep's suite, not on a real server.

Anvil Keep is a Laravel application, so a server that runs PHP 8.3 or newer can run it from a copy of the repository:

1. `composer install --no-dev --optimize-autoloader`, then `npm ci && npm run build` (or copy `public/build` from a computer that has Node.js).
2. Point the site's document root (the folder the web server shows to visitors) at the `public/` folder, and keep the data folder outside it (`storage/app` by default, or `ANVIL_DATA_DIR`).
3. Run `php artisan anvil:setup-code` and open the site: the setup pages ask for the setup code, then where the data is kept (SQLite, MySQL 8 or MariaDB 11.8), your account, your household's name and your currency. Instead of a new account you can bring in an export or restore a backup from another install of the same version.
4. Add the scheduler to cron, so the daily backup is made: `* * * * * php /path/to/anvil-keep/artisan schedule:run`.

For several people sharing one install, MySQL or MariaDB is the better choice. Because this is your financial data, keep the server private: reach it only from your home network or over a private connection, and use HTTPS if you reach it from outside.

Planned: a release ZIP to upload, and updating from inside the app on a server (today only the desktop app installs updates).

See also: [documentation index](../README.md), [databases](../databases.md), [upgrading](../upgrade.md), [security model](../security-model.md).

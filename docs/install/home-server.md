# Install on a home server or web host

Status: planned

This page will explain how to run Anvil Keep on a small server at home, or on ordinary web hosting. The plan is a ZIP file that you upload to the server. You point the site's document root (the folder the web server shows to visitors) at the `public/` folder, then open the site in your browser and finish setup with a setup wizard. The wizard will ask for the first account, the database, and whether to start with sample data. The page will also cover the scheduled jobs the server must run (cron lines), choosing between SQLite, MySQL 8 and MariaDB 11.8, and updating from inside the app. For several people sharing one install, a MySQL or MariaDB database is the recommended choice. Because this is your financial data, the page will also explain how to keep a server private: reaching it only from your home network or over a private connection, and using HTTPS if you reach it from outside. Nothing on this page is built yet.

See also: [documentation index](../README.md), [databases](../databases.md), [upgrading](../upgrade.md), [security model](../security-model.md).

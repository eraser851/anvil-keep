# Install on Windows

Status: **not released.** A release will offer the **Windows installer**, `anvil-keep-<version>-windows-x86_64-setup.exe` (Inno Setup, per user, no administrator rights), built by the release workflow with the update package Settings › Updates takes (see [the release process](../release-process.md)); the workflow has not been started on GitHub for Keep, and nothing has been published. The installer's own trial (`.github/workflows/desktop-trial.yml`, its `installer` job) has not been started for Keep either. What has run for Keep on GitHub (October 26 and 27, 2026): the desktop trial's Windows job, with the portable folder: the launcher, run through `powershell.exe`, set Keep up and served it, the backup and restore drill passed, and a newer version was installed through Settings › Updates. The portable ZIP is not yet released as a way to install.

The desktop app is a folder that you start with a click: it runs on your own computer, listens only to that computer (`127.0.0.1`, port 48081, so it can run beside Anvil Books on 48080), and keeps your data in `%LOCALAPPDATA%\anvil-keep`. The folder holds the program that serves the app (the official FrankenPHP release for Windows), PHP's files, a `php.ini`, the launcher, and an `app` folder with Anvil Keep itself.

It is built from the shared desktop build in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md), the same as Anvil Books', with Keep's names from `product.json`. The installer puts the same folder in your profile, with a Start menu shortcut and an uninstaller that keeps your data unless you ask. The update package, `anvil-keep-<version>-windows-x86_64.zip`, is that folder as one file: Settings › Updates installs it. Its `README.txt` says how to start, stop and update the app.

What happens when it starts: the launcher prepares the data folder (the folders the app writes, an empty SQLite file, a private application key, the database brought up to date), starts the server and the app's own scheduler (for the daily backup) in the background, waits for it to answer, and opens the app in its own window. The first time, the setup pages open: they ask for your account, your household's name and your currency.

What has been checked for Keep on a developer's Windows computer: the trial's "prepare" step stages Keep's app and renders the launcher, the `php.ini` and the server configuration with Keep's name, data folder and port 48081 (October 25, 2026). The launcher has run for Keep only in the trial's Windows job, on GitHub's Windows computer. What Anvil Books' trials found for the same build is in [the desktop build notes](../../packages/platform/desktop/README.md).

Until releases are code-signed (planned), Windows SmartScreen is expected to warn the first time the program runs.

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md), [privacy](../privacy.md).

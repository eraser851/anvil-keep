# Install on Linux

Status: **not released.** A release will offer the **Linux tarball**, `anvil-keep-<version>-linux-x86_64.tar.gz`, which installs for one person with `install.sh` (a menu entry and a systemd user service, no administrator rights) and is removed with `uninstall.sh`, built by the release workflow with the update package Settings › Updates takes (see [the release process](../release-process.md)); the workflow has not been started on GitHub for Keep, and nothing has been published. The tarball's own trial (`.github/workflows/desktop-trial.yml`, its `tarball` job) has not been started for Keep either. What has run for Keep on GitHub (October 26 and 27, 2026): the desktop trial's two Linux jobs, a folder with the program beside the app and one program with the app embedded in it: each set Keep up, signed in and ran the backup and restore drill, and the folder job also installed one version over another. The portable ZIP, the AUR package and the embedded program are not yet released.

The desktop app runs on your own computer, listens only to that computer (`127.0.0.1`, port 48081), and keeps your data in `~/.local/share/anvil-keep`. It is built from the shared desktop build in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md), the same as Anvil Books', with Keep's names from `product.json`: the tarball holds the FrankenPHP program, the app, the runner (`anvil-keep-run`), a launcher, a menu entry, the user service and a `README.txt`. The update package, `anvil-keep-<version>-linux-x86_64.zip`, is the same program folder as one file: Settings › Updates installs it.

The first start opens the setup pages: your account, your household's name and your currency.

## Omarchy users

Omarchy is an Arch Linux based desktop setup. Settings › Appearance can follow the Omarchy theme (Follow Omarchy, from the shared platform). The shared desktop build also has an Omarchy helper (an optional keybinding that opens the app) and an Arch User Repository package; both are tried by the desktop trial and are **not yet released**.

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md), [branding and themes](../branding-theming.md).

# Install on Linux

Status: **not released.** The Linux desktop app can be built by `.github/workflows/desktop-package.yml`, which built `0.1.0-preview.1` on GitHub at `ad6abf3` (October 27, 2026, with a throwaway update key, as a workflow artifact); no package has been published. Keep's desktop trial (`.github/workflows/desktop-trial.yml`) passed on GitHub on `aefc9db` (October 26–27, 2026) in both of its Linux jobs, a folder with the program beside the app and one program with the app embedded in it: each set Keep up, signed in and ran the backup and restore drill, and the folder job also installed one version over another.

The desktop app runs on your own computer, listens only to that computer (`127.0.0.1`, port 48081), and keeps your data in `~/.local/share/anvil-keep`. It is built from the shared desktop build in [`packages/platform/desktop/`](../../packages/platform/desktop/README.md), the same as Anvil Books', with Keep's names from `product.json`: the portable package `anvil-keep-<version>-linux-x86_64.zip` holds the FrankenPHP program, the app, the runner (`anvil-keep-run`), a launcher and a menu entry, and a `README.txt`. An optional per-user service (systemd, no administrator rights) is among the templates.

The first start opens the setup pages: your account, your household's name and your currency.

## Omarchy users

Status: planned. Omarchy is an Arch Linux based desktop setup. An Arch User Repository package (a template exists in the shared build) and an option to follow the Omarchy theme are plans only.

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md), [branding and themes](../branding-theming.md).

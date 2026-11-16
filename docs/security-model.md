# Security model

Status: describes 0.1, a pre-release, with the shared platform's fixes that 0.3 brings. Most of it is the shared platform's (`packages/platform` and `packages/ui`), the same as Anvil Books'.

What Anvil Keep does to protect your records:

- **A strict Content Security Policy** and the other secure headers on every response: scripts, styles, fonts and images come only from the app itself, with no inline code and no CDN or other site. Keep's tests check every screen for inline scripts, styles and event attributes.
- **Setup is locked** with a setup code (printed by `php artisan anvil:setup-code`, or opened for you by the desktop launcher) until it has finished, and closed for good afterwards. The code is never on a command line or in a web address: the desktop launcher leaves it in a file only you can read, which the setup page uses once, for a request from the same computer, within two minutes. Every setup page is rate-limited. The app is marked installed only after the owner's account is saved; a setup that fails part way leaves the wizard open.
- **Signing in** is required for every page except the sign-in page and the health check. Wrong passwords are limited per account and per address. Passwords are stored only as hashes.
- **Owner-only pages:** General (the time zone), Household (the name, logo and accent), Export (a file that holds the whole database), Backups and Updates are for the owner (the first account). Anyone else who is signed in does not see them in Settings and gets a 403.
- **Requests are limited:** 10 MB, except where a large file is expected (setup's restore and import pages, and Settings › Updates). An install behind a reverse proxy can name the host names it answers to (`ANVIL_HOST`) and the proxies it believes about where a request came from (`ANVIL_TRUSTED_PROXIES`); see [configuration](configuration.md#settings-in-the-environment).
- **Updates and logos:** the Windows update helper works out its folders itself and refuses a record that names others; a logo that arrives in an export or a backup is redrawn, as an uploaded one is.
- **Exact money:** amounts are stored as whole cents and worked out with exact decimal math, never floating point.
- **Every change is kept:** adding, editing, deleting, categorizing, transfers, imports and undo are written to the activity history with what changed from what. The history is only ever added to.
- **Backups are encrypted** and checked after they are made. See [backup and restore](backup-restore.md).
- **The desktop app listens only on your own computer** (127.0.0.1, port 48081).
- **Imports never trust a file:** a statement file is read with tolerant readers that refuse what they can't read with a reason, and nothing is imported without a review. Only the last four digits of an account number are kept.

What it does not protect against: someone using your unlocked computer or your signed-in browser; a lost backup key; a home server left open to the internet without HTTPS and a private network; and, until local encryption arrives, someone who can read the data folder.

To report a problem, see [SECURITY.md](../SECURITY.md).

See also: [privacy](privacy.md), [backup and restore](backup-restore.md), [AI providers](ai-providers.md), [architecture](architecture.md).

# Security model

Status: describes 0.1, a pre-release. Most of it is the shared platform's (`packages/platform` and `packages/ui`), the same as Anvil Books'.

What Anvil Keep does to protect your records:

- **A strict Content Security Policy** and the other secure headers on every response: scripts, styles, fonts and images come only from the app itself, with no inline code and no CDN or other site. Keep's tests check every screen for inline scripts, styles and event attributes.
- **Setup is locked** with a setup code (printed by `php artisan anvil:setup-code`, or opened for you by the desktop launcher) until it has finished, and closed for good afterwards. Every setup page is rate-limited.
- **Signing in** is required for every page except the sign-in page and the health check. Wrong passwords are limited per account and per address. Passwords are stored only as hashes.
- **Owner-only pages:** Backups and Updates are for the owner (the first account).
- **Exact money:** amounts are stored as whole cents and worked out with exact decimal math, never floating point.
- **Every change is kept:** adding, editing, deleting, categorizing, transfers, imports and undo are written to the activity history with what changed from what. The history is only ever added to.
- **Backups are encrypted** and checked after they are made. See [backup and restore](backup-restore.md).
- **The desktop app listens only on your own computer** (127.0.0.1, port 48081).
- **Imports never trust a file:** a statement file is read with tolerant readers that refuse what they can't read with a reason, and nothing is imported without a review. Only the last four digits of an account number are kept.

What it does not protect against: someone using your unlocked computer or your signed-in browser; a lost backup key; a home server left open to the internet without HTTPS and a private network; and, until local encryption arrives, someone who can read the data folder.

To report a problem, see [SECURITY.md](../SECURITY.md).

See also: [privacy](privacy.md), [backup and restore](backup-restore.md), [AI providers](ai-providers.md), [architecture](architecture.md).

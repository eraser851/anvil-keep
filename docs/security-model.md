# Security model

Status: planned

This page will explain, in plain words, how Anvil Keep is meant to protect your financial records and what it does not protect against. The main points are planned as follows. The app sends a strict Content Security Policy (a browser rule list) so that scripts and styles come only from the app itself, with no inline code and no CDN or other remote assets. It has no telemetry and no ads. Money is calculated with exact decimal math, and all math is done in code. Important changes are written to an audit trail. The desktop app listens only on your own computer. Your data file and document vault can be encrypted on your machine, and backups are encrypted. In a household, each person sees only what they are meant to see. AI is optional and can only make drafts. The page will also say what is not covered, such as someone using your unlocked computer, a lost passphrase, or a home server left open to the internet without protection, and how to report a problem; see [SECURITY.md](../SECURITY.md). Nothing on this page is built yet.

See also: [privacy](privacy.md), [backup and restore](backup-restore.md), [AI providers](ai-providers.md), [architecture](architecture.md).

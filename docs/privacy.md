# Privacy

Status: describes 0.1, a pre-release. Local encryption of the data file is still planned.

Anvil Keep is local-first: your data lives on your own machine by default, in a folder Home shows you, and the app needs no one else's server to work.

- **No telemetry and no ads.** The app does not count, track or report what you do, and does not phone home. "No telemetry" is a design rule; it has not yet been confirmed by watching the network of an idle desktop app.
- **Your bank data comes from files you download yourself.** Keep reads the OFX, QFX or CSV file you choose, on this computer, and never connects to your bank. A file waits in the data folder between the steps of an import and is removed once it is imported or the import is cancelled; one left behind is removed when another file comes in a day or more later.
- **Only the last four digits** of an account number are ever asked for or kept. The bank's account number from an OFX or QFX file is kept only as a hash, to recognize the next file from the same account.
- **Updates are something you start:** the app never checks for them by itself.
- **Backups are encrypted** with a key file or a passphrase that only you have. A lost key cannot be recovered, by anyone. See [backup and restore](backup-restore.md).
- **An export is not encrypted** and holds the password hashes of the accounts that sign in, so keep it private.

Planned: an option to encrypt the data file and the document vault on your machine; optional AI help, off and hidden until you set it up, which would send information only to the provider you choose (or none, with a local model). See [AI providers](ai-providers.md).

See also: [backup and restore](backup-restore.md), [security model](security-model.md), [FAQ](faq.md).

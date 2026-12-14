# Privacy

Status: describes 0.1, a pre-release, with the attachments and the app lock built for 0.4 in this repository and not released. Local encryption of the data file is still planned.

Anvil Keep is local-first: your data lives on your own machine by default, in a folder Home shows you, and the app needs no one else's server to work.

- **No telemetry and no ads.** The app does not count, track or report what you do, and does not phone home. "No telemetry" is a design rule; it has not yet been confirmed by watching the network of an idle desktop app.
- **Your bank data comes from files you download yourself.** Keep reads the OFX, QFX or CSV file you choose, on this computer, and never connects to your bank. A file waits in the data folder between the steps of an import and is removed once it is imported or the import is cancelled; one left behind is removed when another file comes in a day or more later.
- **Investments make no network call** (built for 0.5). Keep never looks up a symbol or a price: prices are typed or read from a price file or a broker's positions file you choose, and activity from a CSV file you download yourself.
- **Only the last four digits** of an account number are ever asked for or kept. The bank's account number from an OFX or QFX file is kept only as a hash, to recognize the next file from the same account.
- **Updates are something you start:** the app never checks for them by itself.
- **Backups are encrypted** with a key file or a passphrase that only you have. A lost key cannot be recovered, by anyone. See [backup and restore](backup-restore.md).
- **An export is not encrypted** and holds the password hashes of the accounts that sign in, and every attachment, so keep it private.
- **Attachments** (receipts and other files on a transaction) stay in the data folder on your computer, outside the folder the web server serves, each stored once under its SHA-256, and travel in backups (encrypted) and exports (not encrypted). Only PDF, JPEG, PNG and WebP files are taken, checked by their contents. **Pictures are drawn again when added,** so what a phone or camera hides in them (where it was taken, the camera, comments) is not kept; a PDF is kept as it is, with whatever it holds. A file is shown or downloaded only to someone signed in, from its own transaction's page, and is never cached by the browser. Removing an attachment, deleting its transaction, undoing its import or removing the sample household deletes the file from the data folder, unless another transaction still uses the same file. A backup made before the removal still holds it.
- **The app lock** (Settings › Security, off unless the owner turns it on) hides Keep after 5, 15 or 60 minutes without use until a password is typed again. The desktop app does not sign you in by itself; once you have signed in, it stays signed in for up to two hours without use, even if its window is closed and opened again, so on a computer others can reach, the lock is what keeps your figures off a screen left unattended. Without JavaScript the page already on screen stays visible until the next click. See [security model](security-model.md).

Planned: an option to encrypt the data file and the document vault on your machine; optional AI help, off and hidden until you set it up, which would send information only to the provider you choose (or none, with a local model). See [AI providers](ai-providers.md).

See also: [backup and restore](backup-restore.md), [security model](security-model.md), [FAQ](faq.md).

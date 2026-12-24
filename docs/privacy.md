# Privacy

Status: describes 0.1, a pre-release, with the attachments and the app lock built for 0.4, the document vault and tax package built for 0.6, and households and the documents passphrase built for 0.7, in this repository and not released. The database file itself is not encrypted.

Anvil Keep is local-first: your data lives on your own machine by default, in a folder Home shows you, and the app needs no one else's server to work.

- **No telemetry and no ads.** The app does not count, track or report what you do, and does not phone home. "No telemetry" is a design rule; it has not yet been confirmed by watching the network of an idle desktop app.
- **Your bank data comes from files you download yourself.** Keep reads the OFX, QFX or CSV file you choose, on this computer, and never connects to your bank. A file waits in the data folder between the steps of an import and is removed once it is imported or the import is cancelled; one left behind is removed when another file comes in a day or more later.
- **Investments make no network call** (built for 0.5). Keep never looks up a symbol or a price: prices are typed or read from a price file or a broker's positions file you choose, and activity from a CSV file you download yourself.
- **Only the last four digits** of an account number are ever asked for or kept. The bank's account number from an OFX or QFX file is kept only as a hash, to recognize the next file from the same account.
- **Updates are something you start:** the app never checks for them by itself.
- **Backups are encrypted** with a key file or a passphrase that only you have. A lost key cannot be recovered, by anyone. See [backup and restore](backup-restore.md).
- **An export is not encrypted** and holds the password hashes of the accounts that sign in, so keep it private. It holds the attachments and the tax documents only as they are stored, encrypted, and not the key that opens them (built for 0.6). With the documents passphrase on (built for 0.7), it carries that key sealed, so they open only with the passphrase or the recovery key.
- **Attachments** (receipts and other files on a transaction) and **tax documents** (Taxes › Documents) stay in the data folder on your computer, outside the folder the web server serves, and from 0.6 are **encrypted there**, each file with its own key (see [security model](security-model.md#the-vault)): a copied or synced file is unreadable on its own, but the key that opens them is in the same data folder unless your install sets its application key elsewhere, so someone who can read the whole data folder can read them, unless the documents passphrase is on (below). Each is stored once however often it is used, and travels in backups (with the key, inside the backup's encryption, while no passphrase is on) and exports (encrypted, without the key). Only PDF, JPEG, PNG and WebP files are taken, checked by their contents. **Pictures are drawn again when added,** so what a phone or camera hides in them (where it was taken, the camera, comments) is not kept; a PDF is kept as it is, with whatever it holds. A file is shown or downloaded only to someone signed in (from 0.7 not to a viewer), from its own transaction's page, and is never cached by the browser. Removing an attachment, deleting its transaction, undoing its import or removing the sample household deletes the file from the data folder, unless another transaction still uses the same file. A backup made before the removal still holds it.
- **The app lock** (Settings › Security, off unless the owner turns it on) hides Keep after 5, 15 or 60 minutes without use until a password is typed again. The desktop app does not sign you in by itself; once you have signed in, it stays signed in for up to two hours without use, even if its window is closed and opened again, so on a computer others can reach, the lock is what keeps your figures off a screen left unattended. Without JavaScript the page already on screen stays visible until the next click. See [security model](security-model.md).
- **Decrypted copies leave Keep only when you ask:** Taxes › Documents › **Download all documents for a year**, and the tax package with **Include the documents** ticked (off by default). Both ZIPs are not encrypted, and Keep doesn't keep them.

## What still shows with the documents passphrase on

Built for 0.7 and not released. The passphrase (Settings › Documents passphrase, off until the owner turns it on) protects the files: tax documents and attachments. It does not protect the database. Anyone who can read the data folder can still read these in it, without the passphrase:

- each tax document's title, kind, tax year, who sent it, when it came and your note;
- each file's own name, its size, and its SHA-256, a fingerprint that tells someone who already has the same file that you have it too;
- your accounts, balances, transactions, payees, budgets, plans, investments and tax figures;
- the household's people: their names, sign-in names and roles, and whose each account is;
- the history of what each person did, with the names typed at sign-ins that failed.

So give a document a plain title, and leave out of titles and notes what you would not want read. Someone signed in as a viewer sees the titles and names too, but can't open the files. For the database, turn on your system's own disk encryption: BitLocker or device encryption on Windows, full-disk encryption such as LUKS on Linux. See [security model](security-model.md#the-documents-passphrase).

## What people in one household see of each other

Built for 0.7 and not released. Everyone sees every account and every transaction; saying whose an account is changes only where it is counted. The owner can also read what each person did, by day, with when they signed in and out. Members and viewers don't have that page, but the page of a transaction, a document or another record names who changed it, for everyone. See [households](households.md).

## No AI

Keep has no AI and sends nothing to an AI service. See [AI providers](ai-providers.md).

See also: [backup and restore](backup-restore.md), [security model](security-model.md), [FAQ](faq.md).

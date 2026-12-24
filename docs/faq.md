# Frequently asked questions

Status: describes 0.1, a pre-release, with 0.2, 0.3, 0.4, 0.5, 0.6 and 0.7 built in the repository and not released.

Short answers to common questions.

## Can I install Anvil Keep now?

Not as a release: none has been made, and no package has been published. It runs from a copy of the repository (see [home server or web host](install/home-server.md)). The Windows installer and the Linux tarball can be built by the project's release workflow, which has not been started for Keep; Keep's desktop trial on GitHub has tried the portable folder on Windows and Linux, not the installer or the tarball. Do not use it for real financial records before a release.

## Will it cost money?

No. It is free and open source, under the AGPL-3.0-or-later license, with no paywall. No feature will sit behind a payment.

## Where will my data live?

On your own machine, by default. Anvil Keep is local-first. See [privacy](privacy.md).

## Does it send my data anywhere?

No. There is no telemetry and there are no ads, and the app never checks for updates by itself. See [privacy](privacy.md).

## Who owns my data?

You do. Settings › Export downloads everything as one file, and encrypted backups can be restored on a new install, transfers included. Built for 0.3 and not released: transactions, budgets and categories as CSV files, from Spending. See [backup and restore](backup-restore.md) and [features](features.md).

## Does it use AI?

No. There is none in Keep, and nothing is sent to an AI service. All math is done in code. See [AI providers](ai-providers.md).

## Is it financial advice?

No. Plan's goals, emergency-fund gauge, cash flow and debt planner (built for 0.4, not released) show arithmetic on your own records and how it was done. They do not recommend a target, an amount or which debt to pay first, and a lender's own figures can differ from the planner's. See [how Keep works out the numbers](numbers.md).

Investments (built for 0.5, not released) are not investment advice either: Keep records what you enter and does the arithmetic, and never suggests a trade, a holding or a tax position. It shows no annualized return, no comparison with an index and no allocation target. Its gains pages say how each figure is worked out, under Gains › How Keep works out gains.

## Will it do my taxes?

No. Keep is not tax software: it organizes your records for tax time. Built for 0.6 (not released): tax tags, payments and withholding, medical and charitable giving totals, gains by tax year, a vault for your tax documents and a package for your tax preparer. Built for 0.5 (not released): a capital-gains summary for a tax year, shaped to be compared with your broker's year-end form, which is the authority; it does not work out wash sales. See [taxes](taxes.md).

## Does it file my return or give tax advice?

No. Keep does not decide what counts on a return, fill in or print tax forms, or e-file, and it sends nothing to a tax agency. Every Taxes page says: "Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything." Your preparer and the official forms are the authority; Keep's figures are your own records, added up.

## Are my tax documents encrypted?

Yes (built for 0.6, not released). Tax documents and the files attached to transactions are encrypted on disk, each with its own key, and those keys are kept encrypted under the install's application key. A single stored file, the `vault` folder or the database, each on its own, opens nothing, and neither does a backup without its key file or passphrase. But on a default install the application key (`app.key`) is in the data folder too, so **someone who can read the whole data folder can open every document**; only an install that sets its application key in its environment and keeps it elsewhere is protected against that. From 0.7 (not released), the owner can put a passphrase on them, in Settings › Documents passphrase: then nobody opens them without it or its recovery key, even with the whole data folder, and if both are lost the documents can't be opened by anyone. Anyone using Keep while you are signed in, and with a passphrase while the vault is unlocked, can open them too; the app lock helps there. See [security model](security-model.md#the-vault).

## What is in the package I give my preparer?

One ZIP for a tax year, made when you ask on Taxes › Package; Keep doesn't keep it. It holds `summary.pdf` (what is in the package, then a page for each section, every page numbered "page N of M" with the line "This package lists what you recorded in Anvil Keep. It is not a tax return and not tax advice. Your preparer and you decide what applies." at its foot), one CSV per section with a reference on every row, `manifest.json` with each file's SHA-256, and the year's documents, decrypted, only if you tick them. The ZIP is not encrypted. See [taxes](taxes.md#the-package-tab).

## What happens if a document's file is damaged or missing?

Keep says so and never sends a wrong file. A document or attachment whose file is missing, or not the size it was stored at, is marked "Can't be opened" on Taxes › Documents, which lists each one at the top with a link to it. **Check the files** reads and opens every file, to find one changed inside or one this install's key can't open. A damaged file stops backups and exports until its document or attachment is removed or its file is added again, and Settings › Backups and Export say which one it is. A backup made before the damage still holds the file. See [taxes](taxes.md#the-documents-tab-the-vault).

## Can several people in my household use it?

Yes (built for 0.7, not released). The owner adds each person in Settings › People, as a member, who can change the household's records, or a viewer, who can look but not change. Each signs in with their own password. Everyone sees every account; there are no private accounts. The desktop app answers only on its own computer, so people on other computers or phones need an install on a [home server](install/home-server.md). See [households](households.md).

## I forgot my password. What now?

A member or a viewer asks the owner, who makes them a new one-time code in Settings › People (built for 0.7, not released). Keep sends no email, so it can't send a link to set a new one, and there is no such page for the owner: keep the owner's password somewhere safe.

## I forgot the documents passphrase. What now?

Use the recovery key: on Taxes › Documents, "Forgotten the passphrase?" sets a new passphrase with it (built for 0.7, not released). Accounts, transactions and everything else that isn't a stored file open without the passphrase. **If you forget the passphrase and lose the recovery key, your documents can't be opened by anyone: not by you, not by Keep, not by anyone who works on it.** See [security model](security-model.md#the-documents-passphrase).

## Will it connect to my bank?

No. You download a statement file from your bank's website (OFX, QFX or CSV) and import it; Keep reads only the files you choose. Nothing connects to your bank for you.

## Which databases does it support?

SQLite (the default), MySQL 8 and MariaDB 11.8. See [databases](databases.md).

## What is the difference between Anvil Keep and Anvil Books?

Anvil Keep is for personal and household money. Anvil Books is a separate, sibling project for bookkeeping, invoicing and proposals for freelancers and small businesses. They are separate projects with separate repositories.

## How do I report a security problem?

Privately. Follow [SECURITY.md](../SECURITY.md).

## How can I help?

Read [CONTRIBUTING.md](../CONTRIBUTING.md). Contributions are signed off under the Developer Certificate of Origin.

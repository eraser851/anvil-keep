# Taxes

Status: built for 0.6 in this repository, not released, and tested on SQLite, MySQL 8.0 and MariaDB 11.8: **Taxes** is back in the navigation, after Plan, with six tabs: **Year**, **Tags**, **Documents**, **Payments**, **Gains** and **Package**. The capital-gains summary is built for 0.5 (not released), under Plan › Investments › Gains.

> **Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything.**

Every Taxes page opens with that line. The aim is modest: to gather through the year what you may want at tax time, by tax year, and to hand it to the person or software that prepares your return. Keep does not decide what counts on a return. It does not replace tax software, and it does not replace a tax professional.

## Tax tags

A tax tag is a label beside the category, meaning "I may want this at tax time". A transaction keeps its one category, and it can have any number of tags.

- **Starting:** the first time you open Taxes, Keep offers a list of fifteen common tags, with none ticked. Tick the ones you want, make your own, or choose **Not now**. The list stays under **More from the starter list** on the Tags tab. Your tags are listed in the same order everywhere; **Change the order**, at the top of the Tags tab, shows Up and Down on each until you choose Done. Keep doesn't know whether any of them applies to you.
- **A tag's purpose** (Medical, Charitable giving, Withholding, Estimated payment or Other) decides only where its total appears on the Year tab and in the package.
- **Tagging:** on a transaction's page (the **Tax tags** boxes), on the ticked rows in Spending (the bulk bar's **Tag**, with **Add it** or **Remove it**), on a split transaction's lines (each line has its own boxes), by a category's **suggested tax tag**, and by a rule's **Add a tag**. A transfer, a trade's cash leg and a split transaction as a whole take no tag; on a split transaction, tag its lines.
- **What added each tag** is shown with it: "by rule", "by category" or "by you". The import review has a **Tax tag** column that says which tag each new row will get and what adds it.
- **Your own choices win.** Take a tag off an item, and no rule or category adds it to that item again. A rule's page says, under **What it did**, how many items it tagged in each year and which ones you took its tag off.
- **The past changes only when you say so.** A rule's tag goes on past transactions through **Apply to past**, after its preview. A category's suggested tag is set, and goes on past transactions, from **Suggested tax tag** under the category's **Rename** on Spending › Categories, after a preview of the transactions it would tag, from a day you choose.
- **Splitting** a tagged transaction asks which lines take each tag (all ticked to start with). **Undo the split** keeps on the whole transaction the tags every line shared, if you leave that ticked. A tag you took off a line stays off: saving the lines again, changing a line's category, "Apply to past", and undoing and redoing the split never put it back.
- **Retiring** a tag stops it being offered; it stays on its items and in their totals. A tag that was never used can be deleted.
- Spending's **Tax tag** filter shows the transactions with a tag, or with none.

## Tax years

An item counts in the tax year of its date. On a tagged transaction's page you can move it to the year before or the year after, with a reason, for example a gift pledged in December and charged in January. The reason is required. Keep never moves an item by itself, and a moved item says so wherever it is counted: on its page ("moved from 2027"), and on the Year tab, in the list of items moved into the year and the list of those dated in the year but counted in another. A tag added later to a moved transaction counts in the same year.

## The Year tab

For the year you choose, every tag with its purpose, its number of items and its total, grouped by purpose. Each total opens the tag's list for that year (also reached from the Tags tab): every item it counts there, moved items included, with its date, payee (and line, on a split transaction), account, who set the tag and amount, each linking to its transaction, and the total at its foot, the same figure.

- **Amounts are what was spent, given, withheld or paid.** A refund shows with a minus and lowers its tag's total.
- A tag counts each item's whole amount: a transaction with two tags counts in both.
- On a split transaction, a tag is on a line and counts that line's amount only. A paycheck split into its gross pay and what was taken from it counts, for a withholding tag, only the line you tagged.

### Medical, charitable giving and money in

The Year tab also shows, for the year, each with a total that opens the list adding up to it, to the cent:

- **Medical:** every item with a Medical tag, counted once even with two such tags, and its total by the account that paid it, so money from a health savings account shows apart. **Medical** (beside **Overview**) lists them by account, by payee and one by one; choose an account to see only its items. Keep doesn't say what that means for your taxes.
- **Charitable giving:** money given (items with a Charitable giving tag) and **gifts not in money** you type yourself, at the value you state (Keep values nothing), and both together by recipient. **Add a gift not in money** asks for the tax year, its tag, the date, the recipient, what was given and the value; each can be changed or removed, and History keeps every change.
- **Payments and withholding,** each payee's total with your target and "paid less your target", and each Withholding tag's total (see below).
- **Gains** by term, and the pieces left out (see below).
- **Money in by category,** for reference: the same arithmetic as Spending (transfers and the cash of buys and sales left out, a split by its lines). Your wage and tax statements are the record.
- **Moved into the year,** and dated in it but counted in another, with each reason.
- **Documents:** how many the vault holds for the year, and when the latest came.
- **The package:** whether one was made for the year, and if anything it lists changed since (see below).

On **Charitable giving**, each gift shows the documents in the vault that support it, or the mark "No document in the vault" (a mark, not a warning: it only says none is linked), and the Year tab counts the gifts with none. **Medical**, **Charitable giving** and the **Gains** tab show each row's reference in the package (MED-3, CHR-1, GNS-2), so a row on the screen, a line of the PDF and a row of a CSV can be matched.

A year with nothing in it says so and offers **Choose tags**, **Add a document** and **Record a payment**.

## Payments and withholding

The **Payments** tab, for the year you choose:

- **Payments.** Record each estimated payment or payment with an extension as you make it: the tax year it is for, who it was paid to (Federal, State or Other), the kind, the period's label, a due date only as you have it (Keep holds no calendar of tax dates), the date paid and the amount. **A payment's tax year is its own field, not its date**: a January payment for the year before counts in the year before, and the list says "Paid in 2027, for 2026". This is the one place Keep doesn't go by the date.
- **From a transaction.** A transaction with an Estimated payment tag offers **Record as a payment** on its page and on the Payments tab; the form comes linked to it, with its date and amount filled in. A linked payment's amount must equal that transaction's (or split line's) money out; if it doesn't, the form says by how much. Delete the transaction and the payment stays, unlinked, and its history says why. Change the transaction later and the Payments tab says what it shows now.
- **Your target** is a figure you type for a year and a payee, such as one from your preparer, with a note. Keep never suggests one. The tab shows what you paid, your target and **paid less your target**, a subtraction and nothing more.
- **Copy last year's periods** makes the same period labels for the new year, with any due date you typed moved one year later for you to check. Copied periods have no amount and no date paid until you record the payment, and count in no total until then.
- **Withholding** is the total of the paycheck lines you tagged with a Withholding tag, by tag and by month, with the gross pay on the same paychecks (which opens the list of those paychecks) and one paycheck as you split it. Only tagged lines count: Social Security, Medicare or a premium on the same paycheck carry no Withholding tag. Withholding you have only on a statement can be **typed from a statement**; it is listed apart, in no total with the tagged lines, so nothing counts twice.

Recording, changing and removing a payment, a target or a gift not in money is in History, on the item's own page and, for a linked payment, on its transaction's.

## The Documents tab: the vault

**Documents** keeps the papers of a tax year: wage statements, brokerage and interest statements, receipts, letters. Each has a title, a kind, who it is from, when it came, a note, its file, and what it supports: a tag, a transaction or a line. A payment and a gift not in money can each name one too (the **Document** box on their forms).

- **Files:** PDF, JPEG, PNG or WebP, up to 10 MB each. The type is read from the file's bytes, not its name; a photo is drawn again, which drops its hidden data (such as where it was taken). A file of another kind, or a larger one, is refused with the reason, and nothing is kept.
- **Open** decrypts the file, checks it against the SHA-256 recorded when it was added, and sends it; a PDF downloads and a picture opens in the browser. A file that doesn't match, or that this install's key can't open, is not sent: the document's page says it can't be opened, and offers **Restore a backup** or **Remove the document**.
- **Files that can't be opened are marked.** A document whose file is missing from the data folder, or not the size it was stored at, is marked "Can't be opened" in the list on every visit, and listed at the top of the tab with a link to it, together with any attachment on a transaction in the same state. Finding a byte changed inside a file means reading every file, so that waits for **Check the files**: it reads every document and attachment as a backup would, opens each, lists any that is damaged or doesn't open with this install's key, and is recorded in History ("Last checked" says when). A file that no longer matches its checksum stops every backup and export until its document or attachment is removed or its file is added again; the list says so, and so does the document's page.
- **Copy last year's list** starts a year with last year's titles, kinds and senders, each waiting for its file.
- **Remove** keeps a document for 30 days under **Removed**, where **Bring back** returns it and **Remove now** deletes it and its file.
- **Download all documents for 2026** gives one ZIP with every document of the year, decrypted. It is not encrypted: anyone who gets it can read it.

What the encryption does, and doesn't, is said on the tab itself, and in [Security model](security-model.md): the files are encrypted on disk, each with its own key, and the keys are kept encrypted under this install's application key. A stored file, the `vault` folder or the database on its own opens nothing. **Someone who can read the whole data folder can open every document** on an install that keeps its application key there (`app.key`, the default, as the desktop app does); an install that sets its application key in its environment and keeps it elsewhere is protected against that, and so is one with a documents passphrase (Settings › Documents passphrase, built for 0.7, not released). While that is on, the tab has a box to unlock the vault; documents can be added and their titles read without it, and opened, downloaded or checked only after it.

When an install moves to 0.6, Keep encrypts the files attached to transactions before it into the vault as well, once 0.6's database changes have run: one by one, each checked before its plain copy is removed. While it runs, Documents says how many are left; if it stops, it carries on next time, and attachments keep opening throughout. See [upgrading](upgrade.md#upgrading-to-06).

## The Package tab

**Package** makes one ZIP for a tax year, for your preparer, when you ask. Keep doesn't keep it.

- **summary.pdf**, US Letter: a first page with what is in the package and the words "This package lists what you recorded in Anvil Keep. It is not a tax return and not tax advice. Your preparer and you decide what applies.", then a page for each section ticked: tags by purpose, charitable giving, medical, payments and withholding, gains, and money in by category. Every page has a line at its top with the tax year (and the household's name, if one is set), the day it was made and "page N of M", and the same words at its foot.
- **One CSV per section:** `tags.csv`, `charitable.csv`, `medical.csv`, `payments.csv`, `gains.csv`, `income-by-category.csv`. Every row has a reference (TAG, CHR, CHV, MED, PAY, WHF, WHS, GNS, GNL, GNX, INC) and names the transaction and split line, the gift typed by hand, the payment, or the sale and lot it came from.
- **manifest.json:** each file's name, size and SHA-256, Keep's version, and the date made.
- **documents/**, only if you tick **Include the documents for the year, decrypted** (off by default). The ZIP is not encrypted.

Every total in the PDF is the exact sum of the `amount` of the CSV rows whose references it names. `amount` is what was spent, given, withheld or paid (a refund minus); `recorded_amount` is the amount as Keep stores it, with a minus for money out. Amounts are plain decimals with two places; a text cell that starts with `=`, `+`, `-` or `@` is written so a spreadsheet can't run it.

Nothing is sent unless every file was made: a document that can't be opened stops the package with its name and a link to it, and the package can be made without the documents. Each package made is recorded (the year, when, who, its sections and its manifest's SHA-256). If something it listed changes afterwards, the Package and Year tabs say "Changed since the package of" its date, and **What changed** lists each row added, changed or no longer counted. Keep doesn't stop the change.

## The Gains tab

The **Gains** tab shows Plan › Investments › Gains for the tax year as it is: the short-term pieces (held one year or less) and the long-term pieces (sold later than one year after the day acquired), each with its total, and what it leaves out listed apart: a piece whose basis is missing (with a link to enter it) and a piece in a tax-advantaged account. It opens with the same two lines as the summary below. A year with no sales says so and offers the latest year with one.

## The capital-gains summary

Built for 0.5, not released: Plan › Investments › Gains › **Summary for a tax year**. It adds up the year's sale pieces (each lot a sale, a coin-for-coin trade, cash in lieu or a network fee used) as short term and long term: their net proceeds, basis and gain or loss.

- It opens with two lines, always: "Keep does not adjust for wash sales or other rules that can change a gain. Your broker's year-end form may differ."
- **It is not a tax form.** It is shaped so it can be compared with your broker's year-end form, which is the authority. Any difference is for you and your preparer to resolve.
- Sales in an account ticked **tax-advantaged** (ticked by default for the Retirement kind, which an HSA uses too) are left out of its totals and counted under them by name. So are pieces whose basis is missing.
- **Received coins** (staking, rewards, airdrops) are listed apart, at the value you entered when they came in, and are in no total. IRS rulings (Rev. Rul. 2023-14 for staking; Rev. Rul. 2019-24 for an airdrop after a hard fork) treat coins like these as income when received, at their value then, and that value becomes their basis.
- It prints cleanly, and its pieces export as CSV.

**How Keep works out gains** (the fifth view under Gains) lists every rule behind these figures. Six of them are still marked **to be confirmed**: none has been confirmed by a tax preparer, and each names where it was read.

- the holding period: long term when sold later than the one-year anniversary of the day acquired; for a lot acquired on a month's last day, the anniversary is that month's last day a year later (pending a preparer's confirmation; the month-end part rests on Rev. Rul. 66-7, seen only as an excerpt);
- a buy's fee is added to its basis;
- a sale's fee is taken from its proceeds;
- for a fund at average cost, the oldest shares count as sold first for the term;
- tax-advantaged accounts are left out of the summary (to be confirmed for each kind of account);
- lots belong to one account and are not pooled (to be confirmed for the tax year).

Keep's own choices, not tax rules, are said as such on that page: a holding's lot method is fixed after its first sale; cash in lieu is taken from the earliest lot first (no source says which lot); a network fee paid in a coin on a transfer between your own accounts is a small sale at the fee's dollar value. **Wash sales are not worked out,** and neither are mergers, spin-offs or any estimate of tax.

## What it will not do

- It will not estimate your tax return, fill in a tax form, or print onto tax forms.
- It will not file your return electronically, and it will not send anything to a tax agency. There is no e-filing.
- It will not give tax advice. It will not tell you what you should claim, promise a refund, or say that a return is correct.
- It has no AI. Every amount is calculated in code, and each one can be traced back to the calculation that made it.
- It will not send your figures anywhere.

## Who is responsible for the return

You are, with your preparer. Anvil Keep helps you organize information, and the accuracy and filing of your return are up to you. Tax rules change every year, and your situation may be different from what the software assumes. For advice about your own situation, talk to a qualified tax professional.

See also: [features](features.md), [AI providers](ai-providers.md), [privacy](privacy.md), [FAQ](faq.md).

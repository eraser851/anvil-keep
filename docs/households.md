# Households

Status: part of Keep 0.7, built in this repository on December 23, 2026 and not released. An install with one person, its owner, looks as it did before, with two more pages in Settings: People and Documents passphrase.

A household can have several people, each signing in with their own name and password.

## What each person may do

| | Owner | Member | Viewer |
| --- | --- | --- | --- |
| See accounts, transactions, budgets, plans, investments, taxes and reports | Yes | Yes | Yes |
| Change them, and import statements | Yes | Yes | No |
| Open documents and attachments | Yes | Yes | No (their names are shown) |
| Make the year-end package | Yes | Yes | Yes, without the documents |
| With the documents passphrase on: unlock the vault, and lock it again | Yes | Yes | No |
| Household settings, backups, export, updates and the documents passphrase | Yes | No | No |
| Remove the sample household | Yes | No | No |
| Their own appearance | Yes | Yes | Yes |

- The owner is the first account, the one made at setup. There is one owner, and it can't be given to someone else.
- Everyone in the household sees every account. Private accounts are not in 0.7.
- A viewer who asks for a change gets a page that refuses it, and nothing is changed. It says which kind of thing the page changes and whom to ask, never what was asked for.
- A viewer isn't shown the buttons, links and forms that change something, and a member isn't shown the owner's. A transaction's page, which is a form for everyone else, is text for a viewer.

## Settings › People

For the owner only. It lists each person with their sign-in name, their role and when they last signed in, and says what each role can do.

- **Add a person** takes a name, a sign-in name and a role. A sign-in name can be a plain name, such as "luis", or an email address. Keep sends no email.
- **Change** sets the role, makes a new one-time code, turns the person off or on again, or removes them.
- **What they did** is that person's history by day, newest first: what they changed, and what was changed about them. A change Keep made by itself says what started it, such as a rule during that person's import. An import, or a change to many transactions at once, is one line. Locking and unlocking with the app lock are not in the history.

## One-time codes

- Adding a person makes a one-time code to hand to them. It is on the page that answers the form, once: loading that page again never shows the same code. It is in no address, log or history entry. It works once, for 48 hours, in place of a password, and opens nothing but choosing a password of their own (12 characters or more). Until they have, every page leads to that one.
- A code that ran out signs nobody in. The page says so, and whom to ask for a new one.
- A new code can be made for someone who forgot their password. Their old password stops working and they are signed out everywhere.

## Turning someone off

- A person turned off is signed out on their next request and can't sign in, on any computer. Turned on again, they get a new one-time code. Their accounts stay theirs, and nothing they did changes.
- A person who is removed is treated the same way and listed under Removed, where they can be turned on again. Their name stays in the history, and nothing they did is deleted.

## Whose an account is

- An account is **Shared**, which is what every account starts as, or one person's. It is chosen on the account's form, and changes only where the account is counted: everyone can still see it.
- **Whose accounts,** on Accounts, Home, Spending and Reports, shows balances, net worth, spending and the reports for **Everyone**, for **Shared**, or for one person's own accounts only. Shared and each person always add up to Everyone, to the cent.
- The choice is in the page's address, so a page can be bookmarked or printed with it, and it goes with the CSV files made from Spending and Reports.
- The budget, the bills and what needs doing are the household's. Home says how much of the month's budgeted spending is from the accounts chosen; there are no budgets per person.
- Someone who is turned off is left out of the choice unless an account is still theirs. A household of one has no choice to make and is shown none.

## The history

- Signing in, signing out, a sign-in that failed (with the name typed, never the password), and each change to a person are recorded.
- What a rule did while a statement came in says whose import it was.

## The documents passphrase

The owner can put a passphrase on tax documents and attachments, in **Settings › Documents passphrase**. It is off until then. What it protects, and what it doesn't, is in [Security model](security-model.md#the-documents-passphrase).

- **Who may do what:** the owner turns it on, changes it with the present one, makes a new recovery key, turns it off and removes the backups from before it. The owner and members unlock the vault, each in their own session, on Taxes › Documents. A viewer sees the documents' names, as before, and is asked for nothing.
- **Tell members the passphrase yourself.** There is one for the household, and Keep never shows it. Turning a member off doesn't make them forget it: change it if they should no longer know it. A member who holds the recovery key can set a new passphrase with it.
- **Adding a file needs no passphrase:** a member can attach a receipt while the vault is locked, and it opens once the vault is unlocked.

See also: [home server](install/home-server.md#a-household-on-one-home-server), [security model](security-model.md), [privacy](privacy.md), [features](features.md), [databases](databases.md).

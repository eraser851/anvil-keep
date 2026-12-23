# Households

Status: the first part of Keep 0.7, built in this repository on December 23, 2026 and not released. What is described under "Built" works and is tested, and has no pages yet: there is no page to add a person, to choose a password the first time, or to say whose an account is. Until those pages are built, an install has one person, its owner, and looks as it did before.

A household can have several people, each signing in with their own name and password.

## Built

### What each person may do

| | Owner | Member | Viewer |
| --- | --- | --- | --- |
| See accounts, transactions, budgets, plans, investments, taxes and reports | Yes | Yes | Yes |
| Change them, and import statements | Yes | Yes | No |
| Open documents and attachments | Yes | Yes | No (their names are shown) |
| Make the year-end package | Yes | Yes | Yes, without the documents |
| Household settings, backups, export and updates | Yes | No | No |
| Remove the sample household | Yes | No | No |
| Their own appearance | Yes | Yes | Yes |

- The owner is the first account, the one made at setup. There is one owner, and it can't be given to someone else.
- Everyone in the household sees every account. Private accounts are not in 0.7.
- A viewer who asks for a change gets a page that refuses it, and nothing is changed. A transaction's page, which is a form for everyone else, is text for a viewer. Some other pages still show a viewer buttons that are then refused; that is corrected with the pages below.

### One-time codes

- Adding a person makes a one-time code to hand to them, shown once. It works once, for 48 hours, in place of a password, and opens nothing but choosing a password of their own (12 characters or more).
- A new code can be made for someone who forgot their password. Their old password stops working and they are signed out everywhere.

### Turning someone off

- A person turned off is signed out on their next request and can't sign in. Turned on again, they get a new one-time code.
- A person who is removed is treated the same way and no longer listed. Their name stays in the history, and nothing they did is deleted.

### Whose an account is

- An account is **Shared**, which is what every account starts as, or one person's.
- Balances, net worth, spending and the reports can be worked out for **Everyone**, for **Shared**, or for one person's own accounts only. Shared and each person always add up to Everyone, to the cent.
- The budget is the household's. What was spent can be counted for one person; there are no budgets per person.
- Someone who is turned off is left out of the choice unless an account is still theirs.

### The history

- Signing in, signing out, a sign-in that failed (with the name typed, never the password), and each change to a person are recorded.
- What a rule did while a statement came in says whose import it was.

## Not built yet

- The pages: Settings › People, the first sign-in, "Viewers can look but not change", the "Whose" choice on Accounts, Home, Spending and Reports and on an account's form, and the page of what a person did.
- A passphrase for the documents, planned for 0.7.

See also: [security model](security-model.md), [features](features.md), [databases](databases.md).

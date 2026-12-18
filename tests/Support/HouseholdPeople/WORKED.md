# The household's people and "whose", worked by hand

Keep 0.7's test fixture (`KEEP_0.7_PLAN.md`, sections B and G, order step 2). It sits on top of the household's year (`../HouseholdYear`), its October rows (`../HouseholdRows.php`), the 0.4 extension (`../HouseholdPlan`, its two debts opened October 1, 2026, without its thirteenth month), the 0.5 extension (`../HouseholdInvest`) and 0.6's paycheck splits (`../HouseholdTax`). It adds no row: only people, roles and whose each account is.

Decisions H2 to H8 were approved on December 18, 2026, each as the plan recommends. Tony settled two things the same day, each one place in `people.json`: the people are Luis, Sam and Elena (the plan proposed Rosa for the turned-off viewer; she was renamed so that she is not mistaken for the Aunt Rosa of Luis's loan), and the four 0.5 investment accounts belong as listed below (the plan left them to this step).

## What is in this folder

| File | What it holds |
|---|---|
| [people.json](people.json) | The input: the four people (key, name, sign-in name, role, turned on or off) and the Whose of every account, the investment accounts included. A rename is an edit here and nowhere else. |
| [expectations.php](expectations.php) | Works out every Whose figure from the above and the earlier fixtures, with no Keep code: whole cents in PHP integers. `--check` fails when `expected.json` is stale or a cross-check fails. |
| `expected.json` | What `expectations.php` writes. Not edited by hand. |
| [permissions.php](permissions.php) | The permissions matrix: every route of Keep, the platform and the UI package, the plan's rules, and each route's rule. |
| `WORKED.md` | This page: the working, by hand. |

```
php tests/Support/HouseholdPeople/expectations.php          writes expected.json
php tests/Support/HouseholdPeople/expectations.php --check  fails if expected.json is stale
```

`tests/Feature/HouseholdPeopleExpectationsTest.php` runs the same comparison and holds the hand-worked figures below as written-out numbers. `tests/Feature/PermissionsMatrixFileTest.php` checks the matrix against the routes; `tests/Feature/PermissionsMatrixTest.php` walks it.

## The people

| Person | Role | On | What they may do (plan section B) |
|---|---|---|---|
| Dana Moreno | owner | yes | Everything, the household's settings included. The first account (`Owner::is`); no row in `household_people`. |
| Luis Moreno | member | yes | Sees and changes everything but the household's settings and removing the sample household; opens vault files. |
| Sam Moreno | viewer | yes | Sees everything except the vault's files; changes nothing but their own password and appearance. |
| Elena Moreno | viewer | turned off | Signed out everywhere; cannot sign in. Keeps her name in the history. |

## Whose each account is

| Account | Kind | Whose | Why |
|---|---|---|---|
| Everyday Checking | checking | Shared | Plan, section G: "the rest Shared" |
| Joint Savings | savings | Shared | |
| Emergency Fund | savings | Shared | |
| Travel Rewards Visa | credit | Shared | |
| Everyday Cash Mastercard | credit | Dana | Plan, section G |
| Wallet cash | cash | Luis | Plan, section G |
| Car loan | loan | Shared | |
| Health savings (HSA) | other (retirement from 0.5) | Dana | Plan, section G |
| College checking (archived March 2, 2026) | checking | Shared | |
| Fuel Rewards card (archived June 30, 2026) | credit | Shared | |
| Loan from Aunt Rosa (0.4) | loan | Luis | Plan, section G |
| Oakline Home store card (0.4) | credit | Shared | |
| Harborview Brokerage (0.5) | brokerage | Shared | Proposed: every dividend, fee and interest row lands here |
| Retirement IRA (0.5) | retirement | Dana | Proposed: an IRA is one person's |
| Coin exchange (0.5) | crypto exchange | Luis | Proposed: a member's own investment account |
| Hardware wallet (0.5) | crypto wallet | Sam | Proposed: a viewer's own account; the August 20 coin withdrawal moves value from Luis's account to Sam's |

Elena owns nothing, so her figures are all zero: the fixture's person with no account.

## The rule that makes the parts add up

A Whose choice is **Everyone**, **Shared**, or **one person, meaning that person's own accounts only** (H6). A figure for a choice is the same figure worked out over that choice's accounts. Every account is in exactly one part (Shared or one person), so every total is the sum of its parts: **Shared + Dana + Luis + Sam + Elena = Everyone**, to the cent. The script checks this for every integer it writes, in every section (271 cross-checks in all, none failed).

Transfers are never money in or out (as in 0.2). With a choice, a transfer between a shared and a personal account still shows on both sides, so each choice's transfers in and out are listed, and its net worth changes by: money in - money out + transfers in - transfers out + the opening balance of any account opened that month.

## Accounts, October 24, 2026

| Account | Balance | Shared | Dana | Luis |
|---|---:|---:|---:|---:|
| Everyday Checking | $4,218.36 | $4,218.36 | | |
| Joint Savings | $12,650.00 | $12,650.00 | | |
| Emergency Fund | $8,005.12 | $8,005.12 | | |
| Travel Rewards Visa | -$1,284.57 | -$1,284.57 | | |
| Everyday Cash Mastercard | -$318.40 | | -$318.40 | |
| Wallet cash | $142.00 | | | $142.00 |
| Car loan | -$14,872.19 | -$14,872.19 | | |
| Health savings (HSA) | $3,412.88 | | $3,412.88 | |
| Loan from Aunt Rosa | -$1,200.00 | | | -$1,200.00 |
| Oakline Home store card | -$860.00 | -$860.00 | | |
| College checking, Fuel Rewards card | $0.00 | $0.00 | | |
| **Total** | **$9,893.20** | **$7,856.72** | **$3,094.48** | **-$1,058.00** |

- Shared: 4,218.36 + 12,650.00 + 8,005.12 - 1,284.57 - 14,872.19 - 860.00 = **7,856.72**.
- Dana: 3,412.88 - 318.40 = **3,094.48**.
- Luis: 142.00 - 1,200.00 = **-1,058.00**.
- Sam and Elena: **0.00** (no account before the investments).
- 7,856.72 + 3,094.48 - 1,058.00 + 0 + 0 = **9,893.20** = Everyone, the plan's figure and 0.5's "net worth before investments".

## Home, October 24, 2026

| Figure | Everyone | Shared | Dana | Luis |
|---|---:|---:|---:|---:|
| Cash (checking, savings and cash) | $25,015.48 | $24,873.48 | $0.00 | $142.00 |
| Credit cards | -$2,462.97 | -$2,144.57 | -$318.40 | $0.00 |
| Cards owed on | 3 | 2 | 1 | 0 |
| Net worth | $9,893.20 | $7,856.72 | $3,094.48 | -$1,058.00 |
| Spent in October, all | $5,152.23 | $5,061.59 | $66.64 | $24.00 |
| Spent in October, budgeted categories | $5,075.98 | $4,990.84 | $61.14 | $24.00 |

- Cash: Shared 4,218.36 + 12,650.00 + 8,005.12 = 24,873.48; Luis 142.00; 24,873.48 + 142.00 = 25,015.48.
- Credit cards: Shared -1,284.57 - 860.00 = -2,144.57 (the archived card is $0.00 and owes nothing); Dana -318.40; together -2,462.97. Cards owed on: Visa and store card, and Dana's Mastercard: 3.
- Dana's October money out is the Mastercard's five rows: 22.10 (Sprouts) + 14.30 (Lyft) + 8.49 (Walgreens) + 16.25 (Panera) + 5.50 (Sightglass, no category) = **66.64**; without the row with no category, **61.14** in budgeted categories.
- Luis's: the farmers market from Wallet cash, **24.00**.
- Shared = Everyone - Dana - Luis: 5,152.23 - 66.64 - 24.00 = **5,061.59**; 5,075.98 - 61.14 - 24.00 = **4,990.84**. Everyone's figures are 0.2's Home (`spent_all` 515223, `spent_in_budgeted` 507598).
- The budget's own amounts ($5,780.00 for October) stay the household's (H6); only what was spent is split by Whose.

## Spending and Reports: September 2026, by hand

Money in: every paycheck and interest row lands in a shared account, so Shared's money in is Everyone's in every month (September: $6,390.56) and each person's is $0.00.

Dana, the Mastercard's thirteen rows: 18.43 + 5.31 + 20.54 + 13.40 + 27.89 + 24.99 + 39.50 + 18.23 + 41.25 + 6.45 + 8.14 + 9.99 + 17.64 = **251.76** out. Transfers in: the payment from checking on September 15, **142.50**. Net worth: August 31 $3,270.38, September 30 $3,161.12; change -109.26 = 0 - 251.76 + 142.50 - 0.

Luis, Wallet cash's six rows: 24.00 + 27.00 + 36.00 + 35.00 + 30.00 + 18.00 = **170.00** out. Transfers in: the ATM withdrawal of September 12, **100.00**. Net worth: $136.00 to $66.00; change -70.00 = 0 - 170.00 + 100.00 - 0.

Shared: money out $4,012.76 (Everyone) - 251.76 - 170.00 = **3,591.00**. Its transfers: in $4,989.47 (savings 400.00 + 3,800.00, Visa 400.00, car 389.47), out $5,231.97 (checking's six transfers out: 400.00 + 400.00 + 100.00 + 389.47 + 142.50 + 3,800.00). Out less in = 242.50 = 142.50 to Dana + 100.00 to Luis. Net worth $4,896.77 to $7,453.83; change 2,557.06 = 6,390.56 - 3,591.00 + 4,989.47 - 5,231.97.

Everyone: 2,557.06 - 109.26 - 70.00 = **2,377.80** = 6,390.56 - 4,012.76, as 0.3's report has it (transfers cancel out for Everyone).

## October 2026: a debt opened

Luis's net worth goes from $66.00 (September 30) to -$1,058.00 (October 24): change -1,124.00 = 0 - 24.00 (the farmers market) + 100.00 (the ATM withdrawal of October 22) - 0 - 1,200.00 (the Loan from Aunt Rosa, opened October 1 owing $1,200.00, no row). The store card, Shared, opened the same day owing $860.00.

## The year, November 2025 to October 2026

| Figure | Everyone | Shared | Dana | Luis |
|---|---:|---:|---:|---:|
| Money in | $80,815.23 | $80,815.23 | $0.00 | $0.00 |
| Money out | $68,632.26 | $64,751.42 | $2,634.84 | $1,246.00 |

64,751.42 + 2,634.84 + 1,246.00 = 68,632.26. Each month's figures, and each category's, are in `expected.json` under `months`; every Everyone figure equals 0.2's actuals and 0.3's report.

## With the investments (0.5's tests), October 31, 2026

| | Everyone | Shared | Dana | Luis | Sam |
|---|---:|---:|---:|---:|---:|
| Accounts above | $9,893.20 | $7,856.72 | $3,094.48 | -$1,058.00 | $0.00 |
| Investment accounts' value | $56,988.45 | $26,265.73 (brokerage) | $8,247.50 (IRA) | $13,724.17 (exchange) | $8,751.05 (wallet) |
| HSA: its value less its ledger balance | $4.05 | | $4.05 | | |
| **Net worth** | **$66,885.70** | **$34,122.45** | **$11,346.03** | **$12,666.17** | **$8,751.05** |

The HSA bought MWIDX on October 5: its value is $1,412.88 cash + $2,004.05 holdings = $3,416.93, against $3,412.88 in the ledger, so 0.5's net worth is $4.05 higher than the accounts above. 34,122.45 + 11,346.03 + 12,666.17 + 8,751.05 = 66,885.70 = 0.5's `net_worth` for October 31. Every dividend, fee and interest row is the brokerage's, so investments add money in and out to Shared only.

## With 0.6's paycheck splits

Every paycheck lands in Everyday Checking (Shared), so splitting them raises Shared's money in and money out, each month, by everything taken from gross pay, and no person's: $2,617.04 in a month of two $3,091.48 paychecks, $2,711.56 with two of $3,184.22, $4,067.34 in April with three. October to today has two ($2,711.56); 0.6's October figure of $4,067.34 adds the paycheck of October 29.

# The household's tax year 2026, worked by hand

Keep 0.6's test fixture: the Moreno household's tax year 2026. It sits on top of the household's year (`../HouseholdYear`), its October rows (`../HouseholdRows.php`), the 0.4 extension (`../HouseholdPlan`, without its thirteenth month, which only 0.4's tracking tests build) and the 0.5 extension (`../HouseholdInvest`), and is used by 0.6's tests only.

The figures follow the 0.6 plan's recommendations for decisions Z1 to Z21. The plan is proposed, not approved; a decision Tony changes changes the figures here.

Nothing here is tax advice. The tags record what the household chose to gather for its preparer; Keep never says that anything is deductible and never works out tax owed.

## What is in this folder

| File | What it holds |
|---|---|
| [tax.json](tax.json) | The input: four categories the person made (Taxes › Federal withholding, State withholding, Payroll taxes, Estimated payments), six tags chosen from the starter list, three categories' suggested tags, three rules with the "add a tag" action, one tag by hand, one removed tag, one split line's tag, two items moved to another tax year, how the 2026 paychecks are split, 25 new rows (October 29, 2026 to January 14, 2027), four payments and a target, one gift not in money, five documents, and the package's files. |
| [documents.php](documents.php) | Makes the five synthetic one-page PDFs of the vault, the same bytes every time. |
| [expectations.php](expectations.php) | Works out every expected figure from the above, with no Keep code: whole cents in PHP integers. `--check` fails when `expected.json` is stale or a cross-check fails. |
| `expected.json` | What `expectations.php` writes. Not edited by hand. |
| `WORKED.md` | This page: the working, by hand, and the second check. |

Run it after changing `tax.json`:

```
php tests/Support/HouseholdTax/expectations.php          writes expected.json
php tests/Support/HouseholdTax/expectations.php --check  fails if expected.json is stale
```

`tests/Feature/HouseholdTaxExpectationsTest.php` runs the same comparison and holds the hand-worked figures below as written-out numbers.

## What the extension adds, and what it changes

- **Today** becomes January 20, 2027, so a payment made on January 14, 2027 for 2026 is in the past.
- **New rows**, October 29, 2026 to January 14, 2027, only those a 2026 tax figure reads: five paychecks, eight interest rows, a CVS refund, a Kaiser copay, a split Walgreens purchase, Walgreens birthday cards (its tag removed), a Walgreens purchase on the Mastercard, three donations (one on the Visa on December 30, one on the Visa charged January 2, 2027 for a gift made at a December 12 gala), and four IRS estimated payments, the last on January 14, 2027. Everyday spending of those weeks is not added: no tax figure reads it.
- **Nothing dated on or before October 24, 2026 changes a balance.** The one change to earlier rows: every 2026 paycheck is split into six lines (below), its deposit unchanged. Spending's money in and money out for each 2026 month therefore both rise by everything taken from that month's gross pay ($2,617.04 in a month of two $3,091.48 paychecks, $2,711.56 with two of $3,184.22, $4,067.34 in April and October, which have three); `expected.json` lists them under `spending_changes`.

## The rules used

`expectations.php` lists them as T1 to T11 in its header. The ones that decide the figures:

- **A tag counts the item's whole amount.** Items keep the sign Keep stores (money out is minus), but every Taxes figure is shown as a positive amount of what it names (spent, given, withheld, paid), as Spending's report shows money out by category: minus the sum of the items. A refund (plus) lowers it. This is the plan's proposed decision Z21; the CSV files carry both, `amount` by this rule and `recorded_amount` as Keep stores it.
- **Tags go on a transaction that isn't split, or on a split line;** never on a split transaction as a whole, a transfer or a trade leg.
- **The tax year is the year of the date,** unless the person moved the item, with a reason. A payment's tax year is its own field.
- **Charitable giving** is money given (minus the tagged items' sum) plus the value the person stated for gifts not in money. **Withholding** is minus the tagged paycheck lines' sum.
- **Gains** are 0.5's sale pieces sold in 2026; basis missing and tax-advantaged pieces are listed apart and not added.

## The tags, 2026

| Tag | Purpose | Items | Total | How they were tagged |
|---|---|---|---|---|
| Medical and dental | Medical | 45 | $1,494.92 | 34 by the Walgreens and CVS rules, 9 by Health › Doctor's suggested tag, 1 by hand (the HSA's Kaiser pharmacy row, typed with no bank text), 1 split line chosen by hand |
| Charitable giving | Charitable giving | 4 | $265.00 | Giving › Donations' suggested tag (past rows through "Apply to past"); the January 2, 2027 gala gift moved to 2026 |
| Childcare | Other | 11 | $3,805.00 | Kids › Childcare's suggested tag |
| Withholding: federal | Withholding | 26 | $14,020.00 | by hand, on each paycheck's federal income tax line |
| Withholding: state | Withholding | 26 | $7,144.92 | by hand, on each paycheck's state income tax line |
| Estimated payment: federal | Estimated payment | 4 | $1,600.00 | the IRS rule; the January 14, 2027 payment moved to 2026 |

In 2025 the same tags count Medical and dental 8 items, $182.74, Childcare 3 items, $975.00, and **Charitable giving 1 item, $50.00:** the library foundation's gift of December 8, 2025, counted in 2025 by its date. **Nothing counts in 2027:** the gala gift charged to the Visa on January 2, 2027 is moved to 2026 ("Given at the hospice's gala on December 12, 2026; the card was charged January 2"), and the January 14, 2027 payment is moved to 2026 ("Fourth-quarter payment for 2026").

No Social Security, Medicare or health-insurance premium line carries a tag, so none is in any total above: `expectations.php` checks that no tagged item has their categories, and that withholding by month adds up to federal plus state alone.

## Medical

Every Kaiser, Walgreens, CVS, dental and vision item of 2026, with two exceptions the person made: the Walgreens birthday cards of November 21 (the rule tagged them on import; the person removed the tag, which the rule then never adds again) and the household part of the November 18 Walgreens purchase (split into a $29.15 prescription, tagged, and $17.72 of paper towels and batteries, not tagged).

By the account that paid:
- Everyday Checking: Kaiser copays 6 × $30.00 = $180.00, Kaiser member services $350.00, CVS 7 items $177.28 net (six purchases $189.78 less the $12.50 refund), Walgreens 11 items $218.02 (the November 18 prescription line among them): **$925.30**;
- Everyday Cash Mastercard: 17 Walgreens items, **$247.52**;
- Health savings (HSA): Bright Smile Dental $185.00 + Kaiser Permanente Pharmacy $42.10 + Eastbay Vision $95.00 = **$322.10**.

**Total: $925.30 + $247.52 + $322.10 = $1,494.92** (45 items; the refund is one of them, and lowers it).

By payee: Walgreens 28 items $465.54; CVS/Pharmacy 7 items $177.28 (six purchases $189.78, less the refund of $12.50); Kaiser Permanente Copay 6 items $180.00; Kaiser Permanente Member Svcs $350.00; Bright Smile Dental $185.00; Eastbay Vision $95.00; Kaiser Permanente Pharmacy $42.10. Together $1,494.92.

## Charitable giving

| Date | Recipient | Given | Document |
|---|---|---|---|
| Apr 4, 2026 | Alameda County Food Bank | $40.00 | No document in the vault |
| Nov 20, 2026 | Alameda County Food Bank | $50.00 | No document in the vault |
| Dec 30, 2026 (on the Visa, counted in 2026 by its date) | Riverside Animal Rescue | $100.00 | No document in the vault |
| Jan 2, 2027 (on the Visa; moved to 2026: given at the December 12 gala) | Eastbay Hospice | $75.00 | the hospice's letter |
| Sep 12, 2026, not in money: two bags of clothing | Alameda Clothing Closet | $85.00, the value the household stated | the receipt |

Money given $40.00 + $50.00 + $100.00 + $75.00 = **$265.00**; not in money **$85.00**; together **$350.00**. (2025's one gift, the library foundation's $50.00 of December 8, 2025, counts in 2025 and is not here.) "No document in the vault" is a neutral mark and names no threshold.

## Payments and withholding

| Paid | For | Period (typed) | Due (typed) | Amount | Paid from |
|---|---|---|---|---|---|
| Oct 30, 2026 | 2026, Federal | October | — | $500.00 | Everyday Checking |
| Nov 30, 2026 | 2026, Federal | November | — | $300.00 | Everyday Checking |
| Dec 15, 2026 | 2026, Federal | December | — | $300.00 | Everyday Checking |
| Jan 14, 2027 | 2026, Federal | 4th quarter | Jan 15, 2027 | $500.00 | Everyday Checking |

Paid for 2026: **$1,600.00** ($1,100.00 in 2026 and $500.00 in January 2027). The target the household typed ("From my preparer, after the August sale"): $1,750.00. The difference by exact subtraction: $1,600.00 − $1,750.00 = **−$150.00**. Keep shows these three figures and nothing else: no due dates of its own, no word about what the difference means.

Withholding, from the 26 split paychecks: 6 of $3,091.48 (January to March) and 20 of $3,184.22 (from April 2). Each paycheck has six lines. The gross pay was chosen to make Social Security (6.2%) and Medicare (1.45%) land on whole cents (any multiple of $20.00 does) and the lines add up exactly to the deposits already in the fixture:

| Line | Category | Tag | To March | From April |
|---|---|---|---|---|
| Gross pay | Income › Paycheck | — | $4,400.00 | $4,540.00 |
| Federal income tax withheld | Taxes › Federal withholding | Withholding: federal | −$520.00 | −$545.00 |
| State income tax withheld | Taxes › State withholding | Withholding: state | −$265.92 | −$277.47 |
| Social Security | Taxes › Payroll taxes | none | −$272.80 | −$281.48 |
| Medicare | Taxes › Payroll taxes | none | −$63.80 | −$65.83 |
| Health insurance premium, before tax | Bills › Insurance | none | −$186.00 | −$186.00 |
| **Deposit** | | | **$3,091.48** | **$3,184.22** |

- Social Security: $4,400.00 × 0.062 = $272.80; $4,540.00 × 0.062 = $281.48. Medicare: $4,400.00 × 0.0145 = $63.80; $4,540.00 × 0.0145 = $65.83. Exact, no rounding.
- To March: $4,400.00 − $520.00 − $265.92 − $272.80 − $63.80 − $186.00 = $3,091.48. From April: $4,540.00 − $545.00 − $277.47 − $281.48 − $65.83 − $186.00 = $3,184.22.
- Federal: 6 × $520.00 + 20 × $545.00 = $3,120.00 + $10,900.00 = **$14,020.00**.
- State: 6 × $265.92 + 20 × $277.47 = $1,595.52 + $5,549.40 = **$7,144.92**.
- Gross pay: 6 × $4,400.00 + 20 × $4,540.00 = $26,400.00 + $90,800.00 = **$117,200.00**.
- Not tagged, in no tag's total: Social Security 6 × $272.80 + 20 × $281.48 = $7,266.40; Medicare 6 × $63.80 + 20 × $65.83 = $1,699.40; the premium 26 × $186.00 = $4,836.00.
- Gross pay less all five lines: $117,200.00 − $14,020.00 − $7,144.92 − $7,266.40 − $1,699.40 − $4,836.00 = $82,233.28, which is the 26 deposits (6 × $3,091.48 + 20 × $3,184.22).

## Gains, 2026

0.5's pieces sold in 2026, unchanged: short term 6 pieces, proceeds $2,984.16, basis $2,963.60, gain **$20.56**; long term 3 pieces, $6,694.68, $5,850.83, gain **$843.85**. Listed apart and not added: OBCO's sale of February 10 (basis missing) and TGTM in the Retirement IRA (tax-advantaged). The BTC trade of April 22 and the network fee of August 20 are crypto, in the same list. No wash-sale or other adjustment.

## Money in by category, 2026

For reference (the wage and tax statements are the record): Income › Paycheck $117,200.00 (gross, from the split paychecks); Income › Interest $277.63 (Lakeshore's savings interest, checking's "dividend earned" and the brokerage's $8.37); Income › Dividends $42.18 ($19.20 + $19.29 + $3.69 from 0.5); Income › Other income $1,275.00 (the federal tax refund of March 4, $1,240.00, untagged, and a Venmo cash-out, $35.00); money in with no category $45.00 (the Venmo cash-out of October 17). **Total $111,359.81 − $109,720.00 + $117,200.00 = $118,839.81** (only the paychecks' gross changed).

## The vault and the package

Five one-page PDFs, one of each kind but Other: the wage and tax statement, the brokerage's year-end statement, the bank's interest statement, the clothing receipt and the hospice's thank-you letter for the gala gift. Each starts "SYNTHETIC TEST DOCUMENT - NOT A REAL RECORD"; their sizes and SHA-256s are in `expected.json`.

The package for 2026: `summary.pdf` (seven pages: the package, tags by purpose, charitable giving, medical, payments and withholding, gains, money in by category), `tags.csv` 116 rows, `charitable.csv` 5, `medical.csv` 45, `payments.csv` 56 (4 payments, 26 federal and 26 state income tax lines; Social Security and Medicare are not in it), `gains.csv` 11, `income-by-category.csv` 69, and `manifest.json`. Documents are not ticked, so none is in it. Every PDF figure is the sum of the `amount` of the CSV rows with its reference prefix (`MED-3` is the January 27 Kaiser copay: `amount` 30.00, `recorded_amount` −30.00; the CVS refund is `amount` −12.50, `recorded_amount` 12.50).

## The second check

A throwaway script, written apart from `expectations.php` with no tag logic at all (it adds up 2026's Health categories, Kids › Childcare, Giving › Donations and the Income categories straight from the rows, and multiplies the paycheck counts), worked out again: the medical total and its three accounts, childcare, the donations ($190.00 dated 2026, plus the $75.00 moved in from January 2027; $50.00 dated 2025), the 26 paychecks, federal and state withholding, and every Income category's total. It agreed on all of them. A second throwaway pass after the paychecks gained their six lines added each line over the 26 paychecks found by their bank text and agreed with the figures above: gross $117,200.00, federal $14,020.00, state $7,144.92, Social Security $7,266.40, Medicare $1,699.40, premium $4,836.00.

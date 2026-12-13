# The household's investments, worked by hand

Keep 0.5's test fixture: the Moreno household's brokerage, retirement account, coin exchange, hardware wallet and HSA, from November 2025 to October 2026. It sits on top of the household's year (`../HouseholdYear`), its October rows (`../HouseholdRows.php`) and the 0.4 extension (`../HouseholdPlan`), and is used by 0.5's tests only. Nothing in it changes a 0.2, 0.3 or 0.4 figure.

Nothing here is tax or investment advice. The fixture records made-up activity and does the arithmetic Keep is meant to do.

## What is in this folder

| File | What it holds |
|---|---|
| [invest.json](invest.json) | The input: four new accounts, the HSA's change of kind, nine securities, the average-cost method for one fund, 42 activities, and how each sample file is mapped. |
| [samples/prices.csv](samples/prices.csv) | Month-end prices, November 2025 to October 2026: 96 rows, one for a symbol Keep doesn't know. |
| [samples/brokerage-activity.csv](samples/brokerage-activity.csv) | The brokerage's activity as a generic CSV, with a duplicate row, an unknown action, a sale whose sign is flipped, a cash in lieu and an interest payment. |
| [samples/exchange-activity.csv](samples/exchange-activity.csv) | The exchange's activity as a generic CSV, with a duplicate ID, an unknown action, a flipped sign, a coin-for-coin row without a dollar value and a withdrawal whose fee has no dollar value. |
| [samples/brokerage-positions.csv](samples/brokerage-positions.csv) | The brokerage's positions on October 31, 2026, with one quantity that differs from Keep's and the renamed symbol LNMG. |
| [expectations.php](expectations.php) | Works out every expected figure from the above, with no Keep code: exact decimals with bcmath, money in whole cents. `--check` fails when `expected.json` is stale or a cross-check fails. |
| `expected.json` | What `expectations.php` writes. Not edited by hand. |
| `WORKED.md` | This page: the working, by hand, and the second check. |

Run it after changing `invest.json` or a sample:

```
php tests/Support/HouseholdInvest/expectations.php          writes expected.json
php tests/Support/HouseholdInvest/expectations.php --check  fails if expected.json is stale
```

`tests/Feature/HouseholdInvestExpectationsTest.php` runs the same comparison and holds the hand-worked figures below as written-out numbers.

## The rules used

As the 0.5 plan states them, amended December 13, 2026 (the network fee is a small sale; the month-end holding-period rule; the wording points), with Tony's decisions of the same day (value rounded once per holding; interest, a reverse split with cash in lieu and a symbol change added to the fixture). `expectations.php` lists them as I1 to I14 in its header. The ones that decide the figures:

- **Rounding:** every money figure from a quantity is worked exactly and rounded once, half up, to the cent.
- **Part of a lot:** basis = lot's open basis × quantity ÷ lot's open quantity, half up; the lot keeps the rest.
- **Several lots in one sale:** net proceeds shared by quantity, in the order the lots are used, half up, the last piece taking the remainder.
- **The term:** long when sold after the one-year anniversary; the anniversary of a month's last day is that month's last day a year later. Pending the preparer's confirmation.
- **Value:** the whole holding's quantity × the latest price on or before the date, rounded once, half up, to the cent (not per lot). A holding's unrealized gain is its value less the sum of its open lots' basis. Never priced: valued at its open basis, gain $0.00, no percent ("—").
- **Cash in lieu:** a sale of the fraction at the cash paid, taken from the earliest lot first. No source says which lot the fraction comes from; this is Keep's documented choice, consistent with the fixture's other choices (first in, first out; the network fee from the earliest lot).
- **A symbol change:** the security's symbol (and name, if given) changes on the date; lots, basis and dates are untouched, and earlier activity stays with the security. The fixture names a security by its first symbol throughout; a figure's `shown_as` gives the symbol on its date.

## The accounts

| Account | Kind | Tax-advantaged | Cash on October 31, 2025 |
|---|---|---|---|
| Harborview Brokerage (`brk`) | brokerage | no | $15,000.00 |
| Retirement IRA (`ira`) | retirement | yes | $8,000.00 |
| Coin exchange (`exch`) | crypto exchange | no | $20,000.00 |
| Hardware wallet (`wal`) | crypto wallet | no | $0.00 |
| Health savings (HSA) (`hsa`) | other, changed to retirement on October 5, 2026 | yes | its own rows, as in the year |

The four new accounts open with their cash and no transfer from the household's other accounts, so no 0.2 to 0.4 balance moves.

## The sales, by hand

**QRTZ, December 19, 2025** (first in, first out). 5 of lot a02 (25 shares, $1,180.75, bought June 3, 2024).
- Net proceeds: 5 × $56.90 = $284.50 − $4.95 = **$279.55**.
- Basis: 1,180.75 × 5 ÷ 25 = **$236.15**; the lot keeps 20 shares and $944.60.
- Gain **$43.40**, long.

**BTC, December 29, 2025.** 0.01 of lot a08 (0.05 BTC, $4,512.30 + $22.56 = $4,534.86).
- Net proceeds: $875.00 − $4.38 = **$870.62**.
- Basis: 4,534.86 × 0.01 ÷ 0.05 = 906.972 → **$906.97**; the lot keeps 0.04 and $3,627.89.
- Gain **−$36.35** (a loss), short.

**OBCO, February 10, 2026.** All 50 shares of a05, basis unknown. Net proceeds $601.00 − $4.95 = **$596.05**; "basis missing", long (bought September 9, 2024), left out of the summary and counted.

**The trade, April 22, 2026:** 0.02 BTC given for 0.651234567890123456 ETH, valued at $1,702.40, no fee.
- BTC piece: proceeds **$1,702.40**; basis 3,627.89 × 0.02 ÷ 0.04 = 1,813.945 → **$1,813.95** (a half that rounds up); a08 keeps 0.02 and $1,813.94.
- Gain **−$111.55**, short.
- The ETH lot: basis $1,702.40, dated April 22, 2026.

**QRTZ, April 30, 2026, chosen lots** (named to the broker at the sale): 8 from a03 (15 shares, $795.60, bought March 31, 2025), then 12 from a04 (20 shares, $1,014.80, bought April 30, 2025).
- Net proceeds: 20 × $58.75 = $1,175.00 − $4.95 = $1,170.05. a03's share: 1,170.05 × 8 ÷ 20 = **$468.02**; a04 takes the rest, **$702.03**.
- a03's basis: 795.60 × 8 ÷ 15 = **$424.32**. Gain **$43.70**, long: its anniversary is March 31, 2026.
- a04's basis: 1,014.80 × 12 ÷ 20 = **$608.88**. Gain **$93.15**, **short**: bought on a month's last day, its anniversary is April 30, 2026, the sale date, and a sale on the anniversary is not "more than one year".

**The 4:1 split, June 1, 2026.** HLI: a01 30 → 120, a09 10 → 40, the reinvested lot a19 0.197673 → 0.790692. MWIDX: 52.345678 → 209.382712, 19.230769 → 76.923076, 27.223230 → 108.892920. No fraction below the scale, so nothing dropped. Basis and dates unchanged.

**PNWD (Pinewood Labs), bought twice.** May 12, 2026: 250 shares at $3.10 = $775.00 + $4.95 = basis **$779.95** (a38). June 22, 2026: 125 at $2.85 = $356.25 + $4.95 = **$361.20** (a39).

**The 1-for-10 reverse split, July 20, 2026** (a40). a38 250 → 25.000000; a39 125 → 12.500000; together 37.5. Both are exact at 6 places, so nothing is dropped. Basis and dates unchanged.

**Cash in lieu, July 20, 2026** (a41, after the split the same day). The broker pays **$14.70** for the half share.
- The half share comes from the **earliest lot first** (a38), Keep's documented choice, though a38 holds a whole 25 and the fraction sits in a39's 12.5.
- Basis: 779.95 × 0.5 ÷ 25 = 15.599 → **$15.60**; a38 keeps 24.500000 and $764.35.
- Proceeds **$14.70** (no fee), gain **−$0.90** (a loss), **short** (a38 was bought May 12, 2026).
- What's left: 24.5 + 12.5 = 37 whole shares, basis $764.35 + $361.20 = $1,125.55. The $14.70 is cash into the brokerage, a trade leg.

**The symbol change, August 3, 2026** (a37). Lantern Mills, LNTN, becomes **LNMG, Lantern Mills Group**. Its one lot (a06: 20 shares, $410.00, acquired January 15, 2025) is untouched; its opening position stays under the security. Month ends from August 31 show it as LNMG; the positions file of October 31 calls it LNMG.

**Interest, September 30, 2026** (a42). **$8.37** of interest on the brokerage's cash: money in, under Income › Interest. No lot changes.

**TGTM in the IRA, July 9, 2026.** 10 of 30 shares ($2,436.00): proceeds **$880.50**, basis **$812.00**, gain **$68.50**, short. Tax-advantaged: left out of the summary and counted.

**HLI, August 14, 2026** (first in, first out; both terms in one sale). 130 shares: all 120 of a01 (bought March 12, 2024, $2,715.30), then 10 of a09's 40 (bought November 18, 2025, $1,028.45).
- Net proceeds: 130 × $27.15 = $3,529.50 − $4.95 = $3,524.55.
- a01's share: 3,524.55 × 120 ÷ 130 = 3,253.4307… → **$3,253.43**. Whole lot, so basis **$2,715.30**. Gain **$538.13**, long.
- a09's share: **$271.12** (the remainder). Basis 1,028.45 × 10 ÷ 40 = 257.1125 → **$257.11**; the lot keeps 30 shares and $771.34. Gain **$14.01**, short.

**The withdrawal, August 20, 2026: the network fee.** 0.12345678 BTC leaves the exchange; the fee is 0.00001200 BTC worth $1.14; 0.12344478 arrives in the wallet.
- The exchange's lots, first in, first out: a08 0.02 ($1,813.94), a15 0.08 ($7,075.20), a18 0.035 ($2,711.99).
- The fee comes from a08 first: basis 1,813.94 × 0.000012 ÷ 0.02 = 1.088364 → **$1.09**. A sale piece: proceeds **$1.14**, gain **$0.05**, short (a08 was bought November 12, 2025).
- What moves: a08's other 0.019988 with $1,812.85, all of a15 (0.08, $7,075.20), and 0.02345678 of a18: 2,711.99 × 0.02345678 ÷ 0.035 = 1,817.5586… → **$1,817.56**; a18 keeps 0.01154322 and $894.43 at the exchange.
- Check: 0.019988 + 0.08 + 0.02345678 = 0.12344478. The fee's $1.09 is not added to anything that arrives.

**MWIDX, September 21, 2026, average cost.** The pool: 395.198708 shares, $2,617.28 + $1,000.00 + $1,500.00 = $5,117.28.
- The sale's basis: 5,117.28 × 230 ÷ 395.198708 = 2,978.1838… → **$2,978.18**; the pool keeps $2,139.10.
- Oldest shares first: 209.382712 from a07 (bought February 3, 2025, long), then 20.617288 from a11 (bought December 8, 2025, short).
- Net proceeds 230 × $14.20 = $3,266.00. a07's share: 3,266.00 × 209.382712 ÷ 230 = 2,973.2345… → **$2,973.23**; a11 takes **$292.77**.
- Basis shared the same way: a07 2,978.18 × 209.382712 ÷ 230 = 2,711.2148… → **$2,711.21**; a11 **$266.97**.
- Gains: a07 **$262.02** long; a11 **$25.80** short.
- What's left (shown per lot, the pool shared by quantity): a11 56.305788 with $729.08, a20 108.892920 with $1,410.02.

**The send-back, September 28, 2026.** 0.04 BTC from the wallet to the exchange, no network fee in the fixture. First in, first out: all of a08's 0.019988 ($1,812.85), then 0.020012 of a15: 7,075.20 × 0.020012 ÷ 0.08 = 1,769.8612… → **$1,769.86**; the wallet keeps 0.059988 of a15 with $5,305.34.

## The summaries

| Year | Term | Pieces | Net proceeds | Basis | Gain |
|---|---|---|---|---|---|
| 2025 | short | 1 | $870.62 | $906.97 | −$36.35 |
| 2025 | long | 1 | $279.55 | $236.15 | $43.40 |
| 2026 | short | 6 | $2,984.16 | $2,963.60 | $20.56 |
| 2026 | long | 3 | $6,694.68 | $5,850.83 | $843.85 |

2026 short: QRTZ a04 $93.15, HLI a09 $14.01, the trade −$111.55, the network fee $0.05, MWIDX a11 $25.80, the PNWD cash in lieu −$0.90 (new December 13: the short line was 5 pieces, $2,969.46, $2,948.00, $21.46). 2026 long: QRTZ a03 $43.70, HLI a01 $538.13, MWIDX a07 $262.02. Left out of 2026 and counted: one "basis missing" piece (OBCO), one tax-advantaged piece (the IRA). Listed apart: the staking reward of July 31, 2026, 0.001234567890123456 ETH valued at $3.21 when received, not added to Keep's income totals.

## October 31, 2026

| Holding | Quantity | Price | Value | Open basis | Gain |
|---|---|---|---|---|---|
| brk HLI | 30.790692 | $28.62 | $881.23 | $790.54 | $90.69 (11.5%) |
| brk QRTZ | 40 | $62.30 | $2,492.00 | $2,033.75 | $458.25 (22.5%) |
| brk LNMG (was LNTN) | 20 | never priced | $410.00 at cost | $410.00 | $0.00 (—) |
| brk MWIDX | 165.198708 | $14.83 | $2,449.90 | $2,139.10 | $310.80 (14.5%) |
| brk PNWD | 37 | $32.10 | $1,187.70 | $1,125.55 | $62.15 (5.5%) |
| exch BTC | 0.05154322 | $104,872.35 | $5,405.46 | $4,477.14 | $928.32 (20.7%) |
| exch ETH | 0.652469135780246912 | $2,712.987654321 | $1,770.14 | $1,705.61 | $64.53 (3.8%) |
| ira TGTM | 20 | $90.15 | $1,803.00 | $1,624.00 | $179.00 (11.0%) |
| wal BTC | 0.08344478 | $104,872.35 | $8,751.05 | $7,122.90 | $1,628.15 (22.9%) |
| hsa MWIDX | 135.135135 | $14.83 | $2,004.05 | $2,000.00 | $4.05 (0.2%) |
| **Total** | | | **$27,154.53** | **$23,428.59** | **$3,725.94 (15.9%)** |

Each value is the whole holding × the price, rounded once. MWIDX: 165.198708 × 14.83 = 2,449.8968… → **$2,449.90**; worked per lot it would be $835.01 + $1,614.88 = $2,449.89, which is what the fixture had before December 13. The wallet's BTC: 0.08344478 × 104,872.35 = 8,751.0505… → $8,751.05.

Net worth on October 31, 2026: the household's other accounts (October 24's balances, with 0.4's two new debts; nothing is dated after October 24) come to $9,893.20 including the HSA's $3,412.88. With investments:
- brokerage $18,844.90 cash + $7,420.83 holdings = $26,265.73;
- IRA $6,444.50 + $1,803.00 = $8,247.50;
- exchange $6,548.57 + $7,175.60 = $13,724.17;
- wallet $8,751.05;
- HSA $1,412.88 cash (after the $2,000.00 buy) + $2,004.05 = $3,416.93;
- the other accounts without the HSA: $6,480.32.
- **Net worth: $66,885.70.**

Every month end from November 2025 is in `expected.json` (`month_ends`), with each account's cash, holdings and value. On March 31, 2026 QRTZ has no price and is valued at February 28's ("price from Feb 28"); LNTN (LNMG from August) is "at cost (no price)" throughout.

## Spending and the budget

The trade legs (the cash of buys, sells and the reinvestment) are left out of spending and money in and out. October 2026 has two: the QRTZ buy ($311.95) and the HSA's fund buy ($2,000.00). October's money out stays **$5,152.23**, money in **$6,424.48**, and the budget's spending **$5,152.23**, as the 0.2 figures have them; counted as spending, the legs would have made it $7,464.18.

Outside October, 0.5 adds only:
- dividends, money in under Income › Dividends: $19.20 in December 2025, $19.20 in March 2026 (the reinvested quarter), $19.29 in June, $3.69 in September;
- interest, money in under Income › Interest: $8.37 on September 30, 2026;
- the stand-alone account fee, $75.00 on January 30, 2026, spending under Bills › Interest and fees (a category with no budget in the year).

The PNWD buys (May and June) and the cash in lieu (July) are trade legs, left out like the others. Nothing new is dated in October, so October's figures above are unchanged.

## The sample files

- **Brokerage:** 20 rows; 18 import, one for each of the account's activities apart from the opening positions, the splits and the symbol change, which are typed by hand (the file has no ratio or new-symbol column). The four rows added December 13 (the two PNWD buys, the "Cash in Lieu" row with its quantity minus, and the "Interest" row) are dated after May 4, 2026, so the earlier rows keep their line numbers. Line 5 repeats line 4 (same date, kind, symbol, quantity and amount) and is shown as a duplicate. Line 12's "Journal" is an unknown action, listed and not imported. Line 8's sale has a plus quantity where the file's sales are minus: it is read by its action, as a sale of 50. The April 30 sale imports as first in, first out and is changed afterwards to the chosen lots.
- **Exchange:** 12 rows; 8 import. Line 5 repeats line 4's ID. Line 9's "Dust Conversion" is unknown. Line 3's sale has a plus quantity. Two rows are refused with their reason: line 8, a coin-for-coin row with no dollar value, and line 10, a withdrawal whose network fee has no dollar value. They are left out of the household's activity, as if the person had not typed a value.
- **Prices:** 96 rows; 95 read; ZZZQ skipped as unknown (still line 85: PNWD's twelve prices are added after it). QRTZ has no March 2026 price. LNTN is never priced.
- **Positions:** five rows on October 31, 2026. One difference: "Keep has 165.198708 MWIDX, the file 165.512300". The four prices it sets are the price file's for that day, so no value changes. The renamed holding's row says LNMG, the symbol on that day, has no price and sets none.

## The second check

A throwaway script, written apart from `expectations.php` in a different style (Python's exact fractions, each sale worked from hand-coded lot lists, no general replay), worked out again: every sale piece's proceeds, basis and term; the 2026 summary; each holding's quantity, value and open basis on October 31, 2026; the brokerage's cash; and net worth on October 31.

It found one disagreement: it valued the average-cost fund (brk MWIDX) as one pool, $2,449.90, where `expectations.php` valued each lot and added them, $2,449.89, as the plan's rule then said ("per lot summed per holding"). Tony decided on December 13 that value is rounded once per holding, so the fixture now gives $2,449.90.

**December 13, after Tony's decisions,** a second throwaway script (Python's exact fractions, hand-coded lots, the price file and the brokerage file read directly, no replay) worked out again every figure that changed or is new: the six month-end values that move by a cent when the whole holding is rounded once (brk MWIDX on January 31, July 31, August 31 and October 31, 2026; the exchange's BTC on July 31 and its ETH on August 31); PNWD's lots through the reverse split and the cash in lieu, and its value and basis at each month end from May; the cash in lieu piece; the brokerage's cash on September 30 and October 31 from the file's amounts; September's interest; the 2026 short-term line; every holding on October 31, 2026, the unrealized total and its percent; and net worth on October 31. It agreed on all of them. (Its first run differed by $19.20 on the brokerage's cash: it had counted the file's reinvestment row as cash, though a reinvested dividend's two rows net to zero. The script was wrong, not the fixture.)

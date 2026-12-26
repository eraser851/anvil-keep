# How Keep works out the numbers

Status: describes Plan (Goals, the emergency-fund gauge, Cash flow and Debt), built for 0.4 in this repository and not released. Plan's fourth tab, Investments (built for 0.5), has its own page in the app, Gains › **How Keep works out gains**; [taxes](taxes.md#the-capital-gains-summary) lists its rules still to be confirmed. Each of these pages carries the same explanation with your own figures in it, under "How Keep works this out" or "How this is worked out".

Every figure on Plan is arithmetic on what you have recorded and typed. Money is kept in whole cents and worked out with exact decimal math, never floating point. "Half up" means rounded to the nearest cent, with a half cent going away from zero. **None of it is advice:** Keep does not suggest a target, an amount to save or which debt to pay first. It shows the arithmetic and how it was done.

## Goals

A goal has a name, a target amount (for the emergency fund, a number of months or no target instead; see the gauge below) and, if you want one, a target date. Its money is one of three kinds:

- **A whole account:** the goal holds the account's balance. An account can be whole for one goal at most.
- **Earmarked inside an account:** you set amounts aside in an account (and take them back); the goal holds what is set aside, up to that day. One account can hold earmarks for several goals.
- **Recorded by hand:** the goal holds the amounts you record, for money that isn't in an account Keep tracks.

The figures:

- **Saved** is what the goal holds at the end of today, and the **percentage** of the target is rounded down to a whole percent, never above 100.
- **A month needed** is what is left ÷ the months from next month to the target date's month, both counted (at least 1), **rounded up to the cent**, so paying it each month reaches the target. Once the date has passed, the goal says so and shows what is still to save; Keep does not invent a new date.
- **The last 3 months** is the change in what the goal holds from the month end before the last three complete months to the last of them, ÷ 3, half up. When that is above zero and something is left, the goal adds "about N months at this pace" (what is left ÷ that amount, rounded up). The emergency fund shows no pace, since a whole account's change includes its interest.
- **Saved at each month end** is drawn as a chart, from the month the goal started to today, with a sentence and the table behind it.
- **An account holding less than its earmarks** is shown on the goal and in the list, with how much it is short, on every day it was short. Keep never moves or cuts an earmark for you.
- **Reached:** once a goal holds its target, "Mark as reached" is offered. Keep never marks it by itself.

## The emergency-fund gauge

The gauge, at the top of Plan › Goals, says how many months of essential spending the goal you mark as the emergency fund covers.

- **The essential categories** are the money-out categories you mark. The first time, a suggested set is offered ticked (rent or mortgage, utilities, internet, phone, insurance, groceries, fuel, transit, car maintenance, pharmacy, doctor, childcare and school, where you have them); nothing is marked until you save.
- **Essential spending a month** comes from one of three sources, which you choose:
  - **Your history** (the default): the average of the last 6 complete months (the current month never counts), half up. Each month is the money out in the essential categories, counted as Spending counts it (split lines in their own category, refunds lowering their category, transfers left out), plus the payments into loans that a recurring item makes (the transfer linked to the item, or a transfer from the item's account into that loan). The six months are shown as a table. With 3, 4 or 5 complete months since your first transaction, those are averaged; with fewer than 3, there is not enough history, and the gauge asks for one of the other sources.
  - **This month's budget** in the essential categories, plus the loans' payment items due this month that are paid or still expected.
  - **A figure you type**, marked "typed by you" wherever it shows.
- **Months covered** = what the emergency fund holds today ÷ essential spending a month, **rounded down** to one decimal.
- **The target** is yours to set, in months (3 and 6 are offered, or another whole number from 1 to 99) or as the goal's amount, or none at all. There is no default. A target in months is that many times essential spending a month.

## Cash flow

Plan › Cash flow projects the balance of the accounts you pay from, day by day, for the next 30 days (60 and 90 are offered, and marked less certain).

- **Which accounts:** checking and cash accounts are counted unless you switch them off; savings, cards, loans and other accounts only when you switch them on. Archived accounts never are. You can look at one account or at all of them added up.
- **The start** is each account's balance at the end of today.
- **What is added, from tomorrow:**
  - your confirmed, active bills, subscriptions, income and transfers, on their expected dates. An item's end date and a date you skipped are respected, and a date already paid is not counted again. A transfer to an account that is not counted (a card's autopay, a loan payment, savings) is money out; one between two counted accounts moves the money from one to the other;
  - an expected date up to today that nothing paid and you did not skip: from the last 45 days it is **assumed to happen tomorrow** and says so ("Overdue since…", or "Due today, not seen yet"), with "It was paid" and "Skip this one". Older ones are listed and not counted;
  - one-time expected items on their dates, until they are linked to what paid them;
  - **everyday spending**, unless you switch it off: for each account, the money out over the last 90 days ending yesterday (or since the account opened, if that is later) that is not a transfer, not a recurring item's payment and not a one-time item's payment. A payment counts as a recurring item's when it is linked to the item, or when its payee or the bank's text starts with the first two words of the payee of one of that account's recurring items. Refunds are not netted against it. It is spread evenly: through day d of the projection it is the total × d ÷ the days it came from, half up, so the days add up exactly.
- **Not counted:** what Keep has proposed and you have not confirmed, budgets, pending card charges, interest on savings, and transfers with no recurring item behind them (the page says how many there were in the last 90 days). A card or loan that is owed money and has no payment item is listed apart, with "Add its payment"; Keep never fills in the amount.
- **The low point** is the lowest end-of-day balance in the days shown, for each account and for all of them added up.

### The low-balance warning

- Each counted account has a **cushion**, $0.00 unless you set one, and a warning switch. The warning is on for every kind of account except cash; for a cash account you switch it on.
- The warning is the **first day** the projected end-of-day balance goes below the cushion ("below zero" when the cushion is $0.00), with the projected balance and the cause: the largest money-out item that day, or "from everyday spending" when nothing else is due that day.
- It shows on Cash flow, and on Home as **one line for each account it warns about**, earliest first, from the cash-flow view as it first opens (30 days, everyday spending on), each linked to that account's cash flow. There are no notifications.

## The debt planner

Plan › Debt works out a payoff schedule for the loans and cards you owe money on, from the terms you type once for each: the rate a year, worked monthly, daily or not at all; an optional promotional rate until a date; whether the rate can change; and the minimum payment (a fixed amount, a percentage of the balance, or a percentage plus that month's interest, each with an optional floor).

1. **Month 1** is the first full month after the plan's start date. The plan starts from each debt's balance at the end of the start date; what happens between that day and month 1 is neither scheduled nor tracked.
2. **Interest,** each month, for each debt still owed: on the balance carried into the month, half up to the cent, added to the balance before the payment. Monthly: balance × rate ÷ 12. Daily: balance × rate ÷ 365 × the days in that month. A promotional rate applies to a month whose last day is on or before the promotion's last day.
3. **The minimum** is worked out on the balance after interest (a percentage half up, then at least the floor), or is the whole balance if that is smaller.
4. **The monthly amount** is month 1's minimums plus the extra amount you choose, fixed for the whole plan, so a paid-off debt's minimum stays in it. Each debt gets its minimum; the rest goes to the first debt in the order still owed, up to its balance, then to the next, in the same month. A later month whose minimums are above the monthly amount pays them anyway and is marked.
5. **The order:** snowball is the smallest starting balance first; avalanche is the highest regular rate first (the rate after any promotion); your own order is as you set it. The order is fixed at the start and never re-sorted. **Minimums only** is shown beside them as a baseline.
6. **Never paid off:** a plan that has not ended after 600 months, or whose total owed has not fallen for 12 months in a row, stops there and says the debts are never paid off at that payment.

The comparison gives, for each order, the months to debt-free, the month it happens, the interest and the total paid; the total owed by month is drawn as a chart with its sentence and a table that opens under it, and the schedule is listed month by month and debt by debt (the months after the twelfth open in place).

**Tracking a plan you keep.** From month 1, each month once it has ended, for each debt:

- **by balance:** the planned balance after the month less the account's actual balance at the month's end. Less owed than planned is ahead; more is behind. The balance is the measure;
- **paid against planned:** the transfers into the debt's account dated in that month, less the planned payment. A credit that is not a transfer is not counted as a payment; one with no category is listed apart;
- for a card, the new spending that month (money out that is not a transfer or interest and fees), which explains a balance that did not fall.

**Update to the statement's balance.** When a loan's interest is not in its bank files, its balance in Keep falls by the whole payment and the plan looks ahead. On the loan's (or card's) page you can type the lender's balance and its date; Keep shows the one transaction it would add for the difference, and adds it only when you say so, dated that day, in Bills › Interest and fees, marked as typed by you, with both balances in its history.

**Limits.** A lender's own method can differ (average daily balance, interest compounding within the month, rounding to the dollar, payments made during the month), so the schedule can be off by cents to dollars a month. Deferred interest (a promotion that charges back interest if not paid in full) is not modelled. New charges on a card are taken as zero. Fees, penalties and rate changes are not modelled; a rate marked "can change" is taken as constant.

See also: [features](features.md), [privacy](privacy.md), [FAQ](faq.md).

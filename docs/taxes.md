# Taxes

Status: Taxes, the destination, is planned for later, and nothing in it is built. The capital-gains summary is built for 0.5 (not released), under Plan › Investments › Gains.

> **Anvil Keep organizes information for you and your tax preparer. It is not tax advice and does not e-file.**

This page explains what Anvil Keep plans to do about taxes, and what it will not do. The aim is modest: to keep track through the year of what may matter at tax time, and to hand you a clear summary at the end of the year for the person or software that prepares your return. It does not replace tax software, and it does not replace a tax professional. Until it is built, Taxes is left out of the navigation.

## What it plans to do

- **Track deductions** as the year goes by, so you do not have to dig for them at tax time.
- **A year-end summary for your preparer:** the figures you tracked, each traced back to the transactions it came from, on one page you can print or save. The capital-gains summary below is meant to feed it.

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
- It will not let an AI work out a figure. Every amount is calculated in code, and each one can be traced back to the calculation that made it.
- It will not send your figures anywhere. The one exception is an AI provider you choose to set up yourself, and the page on [AI providers](ai-providers.md) will say exactly what is sent.

## Who is responsible for the return

You are, with your preparer. Anvil Keep helps you organize information, and the accuracy and filing of your return are up to you. Tax rules change every year, and your situation may be different from what the software assumes. For advice about your own situation, talk to a qualified tax professional.

See also: [features](features.md), [AI providers](ai-providers.md), [privacy](privacy.md), [FAQ](faq.md).

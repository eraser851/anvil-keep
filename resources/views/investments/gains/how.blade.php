@extends('anvil-ui::layouts.app')

@use('App\Invest\Term')
@use('App\Support\Show')

{{--
    Plan › Investments › Gains › How Keep works out gains (Keep 0.5, plan section H and Y19,
    step 14, mockup YM41): the rules behind Holdings, a holding's page and Gains, in words. The
    rules still to be confirmed come first, each with where it was read; then the holding
    period worked on month-end and leap-day dates; then Keep's own rules. Every sentence says
    what App\Invest does (Replay, HoldingPeriod, HoldingValue, UnrealizedTotal, Gains,
    HoldingMethods, CashLegs) and nothing more. Not advice: the footer, and no sentence says
    what to file or claim.
      cases   the holding-period cases, worked by HoldingPeriod
      part    a part of a lot's basis, worked by Quantity::shareOf()
      across  net proceeds shared across two lots, worked the same way
--}}

@section('title', 'How Keep works out gains')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('investments.gains.tabs')
        <p class="lead">How Keep does the arithmetic behind Holdings, a holding's page and Gains. It is not tax advice: your broker's year-end form is the authority, and how a rule applies to you is a question for a tax preparer.</p>

        <section class="panel" aria-labelledby="gh-confirm">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">6 rules</p>
                    <h2 id="gh-confirm">Still to be confirmed</h2>
                    <p class="muted small">Keep follows each of these as written here, and each is worked out in one place in Keep. Each says where the rule was read; none has been confirmed by a tax preparer.</p>
                </div>
            </div>
            <ol class="stack">
                <li>
                    <h3>The holding period</h3>
                    <p>A sale is long term when its date is later than the one-year anniversary of the day the lot was acquired; short term on the anniversary or before. The anniversary is the same day and month a year later; for a lot acquired on the last day of a month, it is the last day of that month a year later. A lot moved between your own accounts keeps its date; each reinvested dividend and each coin received is a lot of its own, dated the day it came in; an opening position is dated the day you enter as acquired.</p>
                    <p class="muted small"><strong>Pending a preparer's confirmation.</strong> Read in IRC 1222 and IRS Publication 550; the month-end part rests on Rev. Rul. 66-7, seen only as an excerpt.</p>
                </li>
                <li>
                    <h3>A buy's fee is added to its basis</h3>
                    <p>A buy's basis is what was paid plus its fee, in cents.</p>
                    <p class="muted small"><strong>To be confirmed.</strong> Read in IRS Publications 550 and 551.</p>
                </li>
                <li>
                    <h3>A sale's fee is taken from its proceeds</h3>
                    <p>A sale's net proceeds are its proceeds less its fee, in cents. A coin-for-coin trade's fee in dollars is taken from the trade's dollar value the same way.</p>
                    <p class="muted small"><strong>To be confirmed.</strong> Read in the Form 8949 instructions.</p>
                </li>
                <li>
                    <h3>Average cost: the oldest shares count first for the term</h3>
                    <p>For a fund held at average cost, the shares a sale takes are the oldest first, and each piece's term comes from the date of the lot it is taken from; the basis is the pool's average.</p>
                    <p class="muted small"><strong>To be confirmed.</strong> Read in Treas. Reg. 1.1012-1(e).</p>
                </li>
                <li>
                    <h3>Tax-advantaged accounts are left out of the summary</h3>
                    <p>Sales in an account ticked "tax-advantaged" (ticked by default for the Retirement kind, which an HSA uses too) are left out of the summary for a tax year, and counted under it by name. Whether and how they are taxed depends on your own situation. They still count in Holdings, the realized list and net worth.</p>
                    <p class="muted small"><strong>To be confirmed for each kind of account.</strong> Read in IRS Publication 550.</p>
                </li>
                <li>
                    <h3>Lots belong to one account and are not pooled</h3>
                    <p>Each account holds its own lots of a security or a coin: each wallet and each exchange account apart. A sale uses only that account's lots, and nothing adds two accounts' lots together.</p>
                    <p class="muted small"><strong>To be confirmed for the tax year.</strong> Read in Treas. Reg. 1.1012-1(j) and Rev. Proc. 2024-28.</p>
                </li>
            </ol>
        </section>

        <section class="panel" aria-labelledby="gh-term">
            <div class="panel-heading"><div><p class="eyebrow">The holding period, worked</p><h2 id="gh-term">Month-end and leap-day dates</h2><p class="muted small">The anniversary is the last day a sale is still short term. Each row is worked out by the same code that gives every sale piece its term.</p></div></div>
            <div class="table-wrap" role="region" aria-labelledby="gh-term-cap" tabindex="0">
                <table class="report-table two-line">
                    <caption id="gh-term-cap" class="visually-hidden">Acquired and sold dates, the one-year anniversary, and the term Keep gives</caption>
                    <thead><tr><th scope="col">Acquired</th><th scope="col">Anniversary</th><th scope="col">Sold</th><th scope="col">Term</th></tr></thead>
                    <tbody>
                        @foreach ($cases as $c)
                            <tr><th scope="row"><time datetime="{{ $c['acquired'] }}">{{ Show::shortDay($c['acquired']) }}</time></th><td data-label="Anniversary"><time datetime="{{ $c['anniversary'] }}">{{ Show::shortDay($c['anniversary']) }}</time></td><td data-label="Sold"><time datetime="{{ $c['sold'] }}">{{ Show::shortDay($c['sold']) }}</time></td><td class="lead-cell" data-label="Term">{{ $c['term'] === Term::Long ? 'Long' : 'Short' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" aria-labelledby="gh-rules">
            <div class="panel-heading"><div><p class="eyebrow">Keep's own rules</p><h2 id="gh-rules">How the rest is worked out</h2></div></div>
            <ul class="stack">
                <li>
                    <h3>Which lots a sale takes</h3>
                    <p>Each security in each account has one method. <strong>First in, first out</strong>, the default: the lot acquired earliest goes first (lots acquired the same day, in the order they were made). <strong>Chosen lots:</strong> you name the lots and how much of each on the sale, and they must add up to the quantity sold; a sale with none named, such as one imported from a file, is first in, first out until you choose. <strong>Average cost</strong>, for funds and exchange-traded funds only: the account's open lots of the fund share one pool of basis, a sale's basis is the pool × the shares sold ÷ the shares held, rounded half up to the cent (all of it when the whole holding is sold), and the pool keeps the rest. A fund at average cost can't have chosen lots or a lot whose basis is unknown.</p>
                </li>
                <li>
                    <h3>The method is fixed after the first sale</h3>
                    <p>Keep's own rule, not a tax rule: to keep the record simple. Once a holding has a sale in an account (a sale, cash in lieu, the coin given in a trade or a network fee), its method there stays as it is; if that sale is removed, it can change again. Tax rules let you name lots sale by sale (Keep's "Choose lots") and allow a change away from average cost going forward; a later version may allow that.</p>
                </li>
                <li>
                    <h3>Part of a lot, and a sale across lots</h3>
                    <p>Part of a lot takes its share of the lot's basis: the lot's basis × the quantity sold ÷ the lot's quantity, rounded once, half up, to the cent; the lot keeps the rest, so the cents always add up. Selling 4 of 10 shares with a basis of {{ $part['basis']->format() }} takes {{ $part['share']->format() }}, and the 6 left keep {{ $part['kept']->format() }}. A sale across several lots shares its net proceeds by quantity in the order the lots are used, each rounded the same way, the last piece taking what is left: {{ $across['proceeds']->format() }} for 30 shares, 20 from one lot and 10 from another, gives {{ $across['first']->format() }} and {{ $across['last']->format() }}.</p>
                </li>
                <li>
                    <h3>Dividends, reinvested dividends and interest</h3>
                    <p>A dividend is money in, in Income › Dividends; interest is money in, in Income › Interest; neither changes a lot. A reinvested dividend is a new lot dated the day it was reinvested, with the amount as its basis; its cash comes in as a dividend and goes out to the purchase the same day, so it counts as dividend income and the purchase is not spending.</p>
                </li>
                <li>
                    <h3>Fees</h3>
                    <p>A buy's fee is in its basis and a sale's fee comes off its proceeds (above). A coin-for-coin trade's fee in dollars comes off the trade's value and out of the account's cash. A fee on its own is money out in the category you choose; it is in no basis and changes no lot.</p>
                </li>
                <li>
                    <h3>Received coins are listed apart</h3>
                    <p>Coins from staking, rewards or an airdrop are a lot at the value you enter, dated the day received; without a value they are refused. Keep lists them on Received coins and in the summary for the year they came in, and does not add them to its income totals. IRS rulings (Rev. Rul. 2023-14 for staking; Rev. Rul. 2019-24 for an airdrop after a hard fork) treat coins like these as income when received, at their value then, and that value becomes their basis.</p>
                </li>
                <li>
                    <h3>Transfers between your own accounts</h3>
                    <p>Not a sale. The lots move oldest first (or as the pool's share, for a fund at average cost), each part keeping its date and its share of the basis. What arrives must be what was sent, less any network fee.</p>
                </li>
                <li>
                    <h3>A network fee paid in the coin is a small sale</h3>
                    <p>On a transfer between your own accounts, the fee's coins are sold at the fee's dollar value: a sale piece with a gain or loss, taken from the earliest lot before the rest moves, and counted in the summary like any other piece. Its basis is not added to what arrives. A transfer whose fee has no dollar value is refused.</p>
                </li>
                <li>
                    <h3>Coin for coin</h3>
                    <p>A trade is a sale of the coin given at the trade's dollar value (less any fee in dollars), its lots taken oldest first, and a new lot of the coin got, dated the day of the trade, with the dollar value as its basis. A trade without a dollar value is refused.</p>
                </li>
                <li>
                    <h3>Splits and reverse splits</h3>
                    <p>Every open lot's quantity is multiplied by the ratio (4 for 1, or 1 for 10), exactly, to the security's decimal places; a part smaller than those places is dropped from the lot. The split's preview and its row in Activity and on the holding's page say how much was dropped, exactly, so you can record any cash in lieu paid for it. Basis and dates never change.</p>
                </li>
                <li>
                    <h3>Cash in lieu comes from the earliest lot first</h3>
                    <p>The fraction paid in cash is a small sale at the cash paid, taken from the earliest lot first (from the pool, for a fund at average cost); its basis is that part's share, rounded half up to the cent, and its term comes from that lot's date. No source says which lot the fraction comes from; this is Keep's documented choice, the same order as first in, first out.</p>
                </li>
                <li>
                    <h3>A symbol change</h3>
                    <p>The security's symbol, and its name if given, change on that day. No lot, basis or date changes, and earlier activity still shows under the security.</p>
                </li>
                <li>
                    <h3>Basis missing</h3>
                    <p>An opening position can have its basis as "unknown". Its sale pieces say "basis missing" and are left out of the summary's totals and counted; a holding with such a lot has no basis or gain worked out, though its value counts.</p>
                </li>
                <li>
                    <h3>Value and unrealized gain</h3>
                    <p>A holding's value is its whole quantity × the latest price on or before the day, rounded once, half up, to the cent; an older price shows its date. A lot's own value is rounded the same way, so the lots can differ from the holding by a cent. The unrealized gain is the value less the open lots' basis, and its percentage of that basis is rounded half up to one decimal. A holding never priced is valued at its cost, labelled, with a gain of $0.00 and no percentage.</p>
                </li>
                <li>
                    <h3>Rounding</h3>
                    <p>Quantities and prices are kept exactly, never as floating-point numbers. Every dollar figure that comes from a quantity is worked out exactly and rounded once, half up, to the cent.</p>
                </li>
            </ul>
        </section>

        <section class="panel" aria-labelledby="gh-not">
            <div class="panel-heading"><div><p class="eyebrow">Not worked out</p><h2 id="gh-not">What Keep leaves out</h2></div></div>
            <ul>
                <li><strong>Wash sales are not worked out.</strong> Keep does not adjust for wash sales or other rules that can change a gain. Your broker's year-end form may differ.</li>
                <li>Keep has no activity for a merger or a spin-off, and does not estimate any tax.</li>
                <li>The summary for a tax year is not a tax form. It is shaped so it can be compared with your broker's year-end form, which is the authority.</li>
            </ul>
        </section>
    </div>
    @include('partials.advice-foot')
@endsection

{{-- How the planner works its figures out, and its limits (Keep 0.4, plan section D, "Limits"). --}}
<details class="how panel">
    <summary>How Keep works this out</summary>
    <ol>
        <li>Month 1 is the first full month after the start date. The plan starts from each debt's balance at the end of the start date; what happens between that day and month 1 is not in the schedule and is not tracked.</li>
        <li>Each month, for each debt still owed, in order: interest on the balance carried in, half up to the cent, added to the balance. Monthly: balance × rate ÷ 12. Daily: balance × rate ÷ 365 × the days in that month. A promotional rate applies to a month whose last day is on or before its end date.</li>
        <li>Each debt gets its minimum, worked out on the balance after interest, or its whole balance if that is smaller.</li>
        <li>The rest of the monthly amount goes to the first debt in the order still owed, up to its balance, then to the next, in the same month.</li>
        <li>The monthly amount is month 1's minimums plus the extra amount, fixed for the whole plan, so a paid-off debt's minimum stays in it. A later month whose minimums are above it pays them anyway and is marked.</li>
        <li>Snowball: smallest starting balance first. Avalanche: highest regular rate first (the rate after any promotion). Your own order: as you set it. The order is fixed at the start.</li>
        <li>A plan that hasn't ended after 600 months, or whose total owed hasn't fallen for 12 months running, stops: at that payment, the debts are never paid off.</li>
    </ol>
    <p><strong>Limits.</strong></p>
    <ul>
        <li>A lender's own method can differ (average daily balance, interest compounding within the month, rounding to the dollar, payments made inside the month): the schedule can be off by cents to dollars a month.</li>
        <li>Deferred interest (a promotion that charges back interest if not paid in full) is not modelled.</li>
        <li>New charges on a card are taken as zero.</li>
        <li>Fees, penalties and rate changes are not modelled; a rate marked "can change" is taken as constant.</li>
        <li>Nothing on this page says which order to choose.</li>
    </ul>
</details>

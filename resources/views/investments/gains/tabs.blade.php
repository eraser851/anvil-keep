{{--
    Gains' views (Keep 0.5, plan section H, mockups YM35 to YM40): Realized, Unrealized, the
    summary for a tax year and Received coins. "How Keep works out gains" is step 14's page
    (the rules, with every one still to be confirmed) and isn't built yet.
--}}
<nav aria-label="Gains">
    <ul class="view-links">
        <li><a href="{{ route('plan.investments.gains') }}" @if (request()->routeIs('plan.investments.gains')) aria-current="page" @endif>Realized</a></li>
        <li><a href="{{ route('plan.investments.gains.unrealized') }}" @if (request()->routeIs('plan.investments.gains.unrealized')) aria-current="page" @endif>Unrealized</a></li>
        <li><a href="{{ route('plan.investments.gains.summary') }}" @if (request()->routeIs('plan.investments.gains.summary')) aria-current="page" @endif>Summary for a tax year</a></li>
        <li><a href="{{ route('plan.investments.gains.received') }}" @if (request()->routeIs('plan.investments.gains.received')) aria-current="page" @endif>Received coins</a></li>
    </ul>
</nav>

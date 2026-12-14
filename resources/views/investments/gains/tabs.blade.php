{{--
    Gains' views (Keep 0.5, plan section H, mockups YM35 to YM41): Realized, Unrealized, the
    summary for a tax year, Received coins, and "How Keep works out gains" (step 14: the rules,
    with those still to be confirmed first).
--}}
<nav aria-label="Gains">
    <ul class="view-links">
        <li><a href="{{ route('plan.investments.gains') }}" @if (request()->routeIs('plan.investments.gains')) aria-current="page" @endif>Realized</a></li>
        <li><a href="{{ route('plan.investments.gains.unrealized') }}" @if (request()->routeIs('plan.investments.gains.unrealized')) aria-current="page" @endif>Unrealized</a></li>
        <li><a href="{{ route('plan.investments.gains.summary') }}" @if (request()->routeIs('plan.investments.gains.summary')) aria-current="page" @endif>Summary for a tax year</a></li>
        <li><a href="{{ route('plan.investments.gains.received') }}" @if (request()->routeIs('plan.investments.gains.received')) aria-current="page" @endif>Received coins</a></li>
        <li><a href="{{ route('plan.investments.gains.how') }}" @if (request()->routeIs('plan.investments.gains.how')) aria-current="page" @endif>How Keep works out gains</a></li>
    </ul>
</nav>

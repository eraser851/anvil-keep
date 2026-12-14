{{--
    The tabs under Plan (Keep 0.4, X18): Goals, with the emergency-fund gauge at the
    top; Cash flow; Debt; Investments (Keep 0.5, plan step 8).
--}}
@include('partials.sample-banner')
<nav class="subnav" aria-label="Plan">
    <ul class="tabs">
        <li><a href="{{ route('plan') }}" @if (request()->routeIs('plan', 'goals.*', 'gauge', 'gauge.*')) aria-current="page" @endif>Goals</a></li>
        <li><a href="{{ route('cash-flow') }}" @if (request()->routeIs('cash-flow', 'cash-flow.*')) aria-current="page" @endif>Cash flow</a></li>
        <li><a href="{{ route('plan.debt') }}" @if (request()->routeIs('plan.debt', 'plan.debt.*')) aria-current="page" @endif>Debt</a></li>
        <li><a href="{{ route('plan.investments') }}" @if (request()->routeIs('plan.investments', 'plan.investments.*')) aria-current="page" @endif>Investments</a></li>
    </ul>
</nav>

{{--
    The tabs under Spending (mockup question KM3; Keep 0.2 adds Rules and Subscriptions,
    Keep 0.3 Reports, WM8):
    so the sidebar stays the five destinations plus Settings.
--}}
@include('partials.sample-banner')
<nav class="subnav" aria-label="Spending">
    <ul class="tabs">
        <li><a href="{{ route('spending') }}" @if (request()->routeIs('spending')) aria-current="page" @endif>Transactions</a></li>
        <li><a href="{{ route('accounts.index') }}" @if (request()->routeIs('accounts.index')) aria-current="page" @endif>Accounts</a></li>
        <li><a href="{{ route('imports.index') }}" @if (request()->routeIs('imports.index')) aria-current="page" @endif>Imports</a></li>
        <li><a href="{{ route('categories.index') }}" @if (request()->routeIs('categories.index')) aria-current="page" @endif>Categories</a></li>
        <li><a href="{{ route('rules.index') }}" @if (request()->routeIs('rules.index')) aria-current="page" @endif>Rules</a></li>
        <li><a href="{{ route('subscriptions') }}" @if (request()->routeIs('subscriptions')) aria-current="page" @endif>Subscriptions</a></li>
        <li><a href="{{ route('reports.spending') }}" @if (request()->routeIs('reports.*')) aria-current="page" @endif>Reports</a></li>
    </ul>
</nav>

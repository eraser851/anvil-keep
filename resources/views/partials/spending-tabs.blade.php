{{--
    The tabs under Spending (mockup question KM3): Transactions, Accounts, Imports
    and Categories, so the sidebar stays the five destinations plus Settings.
--}}
<nav class="subnav" aria-label="Spending">
    <ul class="tabs">
        <li><a href="{{ route('spending') }}" @if (request()->routeIs('spending')) aria-current="page" @endif>Transactions</a></li>
        <li><a href="{{ route('accounts.index') }}" @if (request()->routeIs('accounts.index')) aria-current="page" @endif>Accounts</a></li>
        <li><a href="{{ route('imports.index') }}" @if (request()->routeIs('imports.index')) aria-current="page" @endif>Imports</a></li>
        <li><a href="{{ route('categories.index') }}" @if (request()->routeIs('categories.index')) aria-current="page" @endif>Categories</a></li>
    </ul>
</nav>

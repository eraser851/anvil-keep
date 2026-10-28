{{--
    The tabs under Budget (Keep 0.2): the month, and the bill calendar.
--}}
@include('partials.sample-banner')
<nav class="subnav" aria-label="Budget">
    <ul class="tabs">
        <li><a href="{{ route('budget') }}" @if (request()->routeIs('budget')) aria-current="page" @endif>Month</a></li>
        <li><a href="{{ route('bills.index') }}" @if (request()->routeIs('bills.index')) aria-current="page" @endif>Bills</a></li>
    </ul>
</nav>

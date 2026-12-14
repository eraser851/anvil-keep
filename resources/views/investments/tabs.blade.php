{{--
    Plan › Investments (Keep 0.5, mockups YM1 onward): Plan's tabs, then the second row:
    Holdings (the landing page, step 11), Activity, Gains (step 11) and Prices, as the mockups
    draw it, with Securities (plan section B; no mockup draws that page) after Activity.
--}}
@include('plan.tabs')
<nav class="subnav subnav-2" aria-label="Investments">
    <ul class="tabs">
        <li><a href="{{ route('plan.investments') }}" @if (request()->routeIs('plan.investments', 'plan.investments.holding')) aria-current="page" @endif>Holdings</a></li>
        <li><a href="{{ route('plan.investments.activity') }}" @if (request()->routeIs('plan.investments.activity', 'plan.investments.activity.*')) aria-current="page" @endif>Activity</a></li>
        <li><a href="{{ route('plan.investments.securities') }}" @if (request()->routeIs('plan.investments.securities', 'plan.investments.securities.*')) aria-current="page" @endif>Securities</a></li>
        <li><a href="{{ route('plan.investments.gains') }}" @if (request()->routeIs('plan.investments.gains', 'plan.investments.gains.*')) aria-current="page" @endif>Gains</a></li>
        <li><a href="{{ route('plan.investments.prices') }}" @if (request()->routeIs('plan.investments.prices', 'plan.investments.prices.*')) aria-current="page" @endif>Prices</a></li>
    </ul>
</nav>

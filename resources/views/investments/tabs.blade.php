{{--
    Plan › Investments (Keep 0.5, mockups YM1 onward): Plan's tabs, then the second row.
    The mockups' row is Holdings, Activity, Gains and Prices; until Holdings and Gains are
    built (plan step 11) it shows the tabs there are: Activity, the securities the activity
    names (plan section B; no mockup draws that page), and Prices (plan step 9).
--}}
@include('plan.tabs')
<nav class="subnav subnav-2" aria-label="Investments">
    <ul class="tabs">
        <li><a href="{{ route('plan.investments.activity') }}" @if (request()->routeIs('plan.investments.activity', 'plan.investments.activity.*')) aria-current="page" @endif>Activity</a></li>
        <li><a href="{{ route('plan.investments.securities') }}" @if (request()->routeIs('plan.investments.securities', 'plan.investments.securities.*')) aria-current="page" @endif>Securities</a></li>
        <li><a href="{{ route('plan.investments.prices') }}" @if (request()->routeIs('plan.investments.prices', 'plan.investments.prices.*')) aria-current="page" @endif>Prices</a></li>
    </ul>
</nav>

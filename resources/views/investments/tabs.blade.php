{{--
    Plan › Investments (Keep 0.5, mockups YM1 onward): Plan's tabs, then the second row.
    The mockups' row is Holdings, Activity, Gains and Prices; until Holdings, Gains and
    Prices are built (plan steps 9 to 12) it shows the tabs there are: Activity, and the
    securities the activity names (plan section B; no mockup draws that page).
--}}
@include('plan.tabs')
<nav class="subnav subnav-2" aria-label="Investments">
    <ul class="tabs">
        <li><a href="{{ route('plan.investments.activity') }}" @if (request()->routeIs('plan.investments.activity', 'plan.investments.activity.*')) aria-current="page" @endif>Activity</a></li>
        <li><a href="{{ route('plan.investments.securities') }}" @if (request()->routeIs('plan.investments.securities', 'plan.investments.securities.*')) aria-current="page" @endif>Securities</a></li>
    </ul>
</nav>

{{--
    The tabs under Taxes (Keep 0.6, plan section J): Year, Tags, Documents, Payments, Gains and
    Package. Every Taxes page says what Keep is and isn't here (Z1),
    in a line above the tabs.
--}}
@include('partials.sample-banner')
<p class="notice info tax-line" role="note" data-tax-disclaimer>Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything.</p>
<nav class="subnav" aria-label="Taxes">
    <ul class="tabs">
        <li><a href="{{ route('taxes') }}" @if (request()->routeIs('taxes', 'taxes.medical', 'taxes.charitable', 'taxes.income', 'taxes.gifts.*')) aria-current="page" @endif>Year</a></li>
        <li><a href="{{ route('taxes.tags') }}" @if (request()->routeIs('taxes.tags', 'taxes.tags.*')) aria-current="page" @endif>Tags</a></li>
        <li><a href="{{ route('taxes.documents') }}" @if (request()->routeIs('taxes.documents', 'taxes.documents.*')) aria-current="page" @endif>Documents</a></li>
        <li><a href="{{ route('taxes.payments') }}" @if (request()->routeIs('taxes.payments', 'taxes.payments.*')) aria-current="page" @endif>Payments</a></li>
        <li><a href="{{ route('taxes.gains') }}" @if (request()->routeIs('taxes.gains')) aria-current="page" @endif>Gains</a></li>
        <li><a href="{{ route('taxes.package') }}" @if (request()->routeIs('taxes.package', 'taxes.package.*')) aria-current="page" @endif>Package</a></li>
    </ul>
</nav>

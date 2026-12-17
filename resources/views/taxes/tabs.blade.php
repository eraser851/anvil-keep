{{--
    The tabs under Taxes (Keep 0.6, plan section J): Year and Tags so far; Documents,
    Payments, Gains and Package come with 0.6's later steps. Every Taxes page says
    what Keep is and isn't here (Z1).
--}}
@include('partials.sample-banner')
<nav class="subnav" aria-label="Taxes">
    <ul class="tabs">
        <li><a href="{{ route('taxes') }}" @if (request()->routeIs('taxes')) aria-current="page" @endif>Year</a></li>
        <li><a href="{{ route('taxes.tags') }}" @if (request()->routeIs('taxes.tags', 'taxes.tags.*')) aria-current="page" @endif>Tags</a></li>
    </ul>
</nav>
<p class="notice info" role="note" data-tax-disclaimer>Keep organizes your records for tax time. It isn't tax advice, and it doesn't file anything.</p>

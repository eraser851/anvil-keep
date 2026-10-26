{{-- The two ways to add a transaction: money in or out, or a transfer between two of your accounts. --}}
<nav aria-label="Kind of transaction">
    <ul class="tabs">
        <li><a href="{{ route('transactions.create', array_filter(['account' => request()->query('account')])) }}" @if (request()->routeIs('transactions.create')) aria-current="page" @endif>Money in or out</a></li>
        <li><a href="{{ route('transfers.create', array_filter(['from' => request()->query('account')])) }}" @if (request()->routeIs('transfers.create')) aria-current="page" @endif>Transfer</a></li>
    </ul>
</nav>

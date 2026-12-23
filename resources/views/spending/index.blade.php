@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Transactions\TransactionList')

@section('title', 'Spending')
@section('eyebrow', 'Spending')
@section('heading', 'Spending')

@section('actions')
    <x-change-link class="button primary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
    <x-change-link class="button secondary" href="{{ route('transactions.create', array_filter(['account' => $account?->id])) }}">Add a transaction</x-change-link>
    {{-- Keep 0.3 (W7): the export starts from the list's filters. --}}
    <a class="button secondary" href="{{ route('spending.export', array_filter(['account' => $account?->id, 'category' => $category, 'month' => $month ?? 'all', 'q' => $search !== '' ? $search : null]) + $whoseQuery) }}">Export</a>
@endsection

@section('content')
    @php
        $back = request()->fullUrl();
        $single = $account !== null;
        $filtered = $account !== null || $category !== null || $search !== '' || $tag !== null;
    @endphp

    @include('partials.spending-tabs')

    <div class="stack-lg">
        @include('partials.status')
        @include('partials.rule-offer')

        <section class="panel" aria-label="Filters">
            <form class="filters" method="get" action="{{ route('spending') }}" novalidate>
                @if ($whoseChoices !== [])
                    {{-- Keep 0.7 (H6): whose accounts are counted; the accounts offered beside it are theirs. --}}
                    <div class="field">
                        <label for="whose">Whose accounts</label>
                        <select id="whose" name="whose">
                            @foreach ($whoseChoices as $choice)
                                <option value="{{ $choice->key }}" @selected($choice->key === $whose->key)>{{ $choice->label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="field">
                    <label for="f-account">Account</label>
                    <select id="f-account" name="account">
                        <option value="" @selected($account === null)>All accounts</option>
                        @include('partials.account-options', ['accounts' => $accounts, 'selected' => $account?->id])
                    </select>
                </div>
                <div class="field">
                    <label for="f-category">Category</label>
                    <select id="f-category" name="category">
                        <option value="" @selected($category === null)>All categories</option>
                        <option value="none" @selected($category === TransactionList::NEEDS_CATEGORY)>Needs a category{{ $needCategory > 0 ? " ($needCategory)" : "" }}</option>
                        @include('partials.category-options', ['categories' => $categories, 'selected' => is_int($category) ? $category : null])
                        @if ($retired->isNotEmpty())
                            <optgroup label="Retired">
                                @foreach ($retired as $old)
                                    <option value="{{ $old->id }}" @selected($category === $old->id)>{{ $old->label() }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                </div>
                <div class="field">
                    <label for="f-month">Month</label>
                    <select id="f-month" name="month">
                        @if ($month !== null && ! isset($months[$month]))
                            <option value="{{ $month }}" selected>{{ $monthLabel }}</option>
                        @endif
                        @foreach ($months as $key => $label)
                            <option value="{{ $key }}" @selected($month === $key)>{{ $label }}</option>
                        @endforeach
                        <option value="all" @selected($month === null)>All months</option>
                    </select>
                </div>
                @if ($taxTags->isNotEmpty())
                    {{-- Keep 0.6: the tax tag filter. --}}
                    <div class="field">
                        <label for="f-tag">Tax tag</label>
                        <select id="f-tag" name="tag">
                            <option value="" @selected($tag === null)>Any or none</option>
                            <option value="none" @selected($tag === TransactionList::NO_TAG)>No tag</option>
                            @foreach ($taxTags as $t)
                                <option value="{{ $t->id }}" @selected($tag === $t->id)>{{ $t->name }}@if ($t->isRetired()) (retired)@endif</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="field">
                    <label for="f-search">Search</label>
                    <input id="f-search" name="q" type="search" value="{{ $search }}" placeholder="Payee, memo or amount">
                </div>
                <div class="filter-actions">
                    <label class="choice"><input type="checkbox" name="uncategorized" value="1" @checked($uncategorized)><span>Only uncategorized ({{ $needs }})</span></label>
                    <button type="submit" class="button secondary">Show</button>
                    <a href="{{ route('spending', $whoseQuery) }}">Clear filters</a>
                </div>
            </form>
            @if (! $whose->isEveryone())
                <p class="muted">Only {{ $whose->accountsOf() }} are counted. {{ $whose->elsewhere() }}</p>
            @endif
        </section>

        @if ($spending !== null)
            <section class="stat-strip" aria-label="{{ $monthLabel }}">
                <div><p>Money in</p><strong class="amount">{{ $spending->totalIn->format() }}</strong><small class="stat-note">{{ Str::before($monthLabel, ' ') }}, transfers left out</small></div>
                <div><p>Money out</p><strong class="amount">{{ $spending->totalOut->format() }}</strong><small class="stat-note">{{ Str::before($monthLabel, ' ') }}, transfers left out</small></div>
                <div><p>Left over</p><strong class="amount">{{ $spending->leftOver()->format() }}</strong><small class="stat-note">Money in less money out</small></div>
                <div><p>Need a category</p><strong>{{ number_format($needCategory) }}</strong><small class="stat-note">@if ($needCategory > 0)<a href="{{ route('spending', ['category' => 'none', 'month' => 'all'] + $whoseQuery) }}">Show only these</a>@else All sorted @endif</small></div>
            </section>
        @endif

        @if ($rule !== null)
            <p class="notice info" role="status"><strong>What the rule {{ $rule->name }} set.</strong> <a href="{{ route('spending', ['month' => $month ?? 'all'] + $whoseQuery) }}">Show every transaction</a></p>
        @endif

        @if ($rows->isEmpty())
            @if ($accounts->isEmpty() && $whose->isEveryone())
                <x-empty-state illustration="accounts" title="No accounts yet" viewer="Transactions show here once an account is added.">
                    Add an account first, then import a statement or add transactions by hand.
                    <x-slot:actions>
                        <x-change-link class="button primary" href="{{ route('accounts.create') }}">Add an account</x-change-link>
                        <x-change-link href="{{ route('imports.create') }}">Import a statement instead</x-change-link>
                    </x-slot:actions>
                </x-empty-state>
            @elseif ($filtered || $uncategorized || $rule !== null)
                <x-empty-state illustration="no-results" title="Nothing matches">
                    @if ($search !== '')No transaction in {{ $monthLabel }} matches <q>{{ $search }}</q>.@else No transaction in {{ $monthLabel }} matches these filters.@endif
                    @if ($elsewhere > 0) {{ App\Support\Show::count($elsewhere, 'transaction matches', 'transactions match') }} in other months: try All months.@endif
                    <x-slot:actions>
                        @if ($month !== null && $search !== '')
                            <a class="button primary" href="{{ route('spending', array_filter(['q' => $search, 'month' => 'all', 'account' => $account?->id, 'category' => $category]) + $whoseQuery) }}">Search all months</a>
                        @endif
                        <a href="{{ route('spending', $whoseQuery) }}">Clear the filters</a>
                    </x-slot:actions>
                </x-empty-state>
            @else
                <x-empty-state illustration="no-results" title="Nothing in {{ $monthLabel }}" viewer="No transaction is dated in this month.">
                    Import a statement, or add a transaction by hand.
                    <x-slot:actions>
                        <x-change-link class="button primary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
                        <a href="{{ route('spending', ['month' => 'all'] + $whoseQuery) }}">All months</a>
                    </x-slot:actions>
                </x-empty-state>
            @endif
        @else
        <section class="panel" aria-labelledby="txns-title">
            <div class="panel-heading"><div><p class="eyebrow">{{ $account?->name ?? Str::ucfirst($whose->accountsOf()) }}</p><h2 id="txns-title">{{ $monthLabel }}</h2></div></div>

                @include('partials.bulk-bar', ['id' => 'bulk-spending', 'categories' => $categories, 'back' => $back])

                <div class="table-wrap">
                    <table class="txn-table" data-bulk-table="bulk-spending">
                        <caption class="visually-hidden">Transactions in {{ $account?->name ?? ($whose->isEveryone() ? 'every account' : $whose->accountsOf()) }}, {{ $monthLabel }}, newest first</caption>
                        <thead><tr>@can('change-household')<th scope="col" class="col-select"><input type="checkbox" aria-label="Select every transaction on this page" hidden></th>@endcan<th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col" class="col-category">Category</th><th scope="col" class="col-account">Account</th><th scope="col" class="col-amount">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $transaction)
                                @include('partials.transaction-row', ['transaction' => $transaction, 'bulk' => 'bulk-spending', 'balance' => null, 'single' => $single])
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @include('partials.pager', [
                    'total' => $total, 'page' => $page, 'perPage' => $perPage, 'what' => '',
                    'note' => $single ? '' : 'A transfer between your accounts shows once, with both accounts, and isn\'t counted as money in or out.',
                ])
        </section>
        @endif

        @if ($spending !== null && ($spending->out !== [] || $spending->in !== []))
            <section class="panel" aria-labelledby="bycat-title">
                <div class="panel-heading"><div><p class="eyebrow">{{ $monthLabel }}</p><h2 id="bycat-title">Money in and out by category</h2></div></div>
                <div class="grid-2 breakdown-grid">
                    @include('spending.breakdown', ['totals' => $spending->out, 'sum' => $spending->totalOut, 'side' => 'Money out'])
                    @include('spending.breakdown', ['totals' => $spending->in, 'sum' => $spending->totalIn, 'side' => 'Money in'])
                </div>
                <p class="muted small">A refund in a spending category lowers that category's money out. Transfers between your accounts are left out of both sides.</p>
            </section>
        @endif
    </div>
@endsection

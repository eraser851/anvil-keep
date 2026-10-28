@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', $account->name)
@section('heading', $account->name)

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Accounts' => route('accounts.index'), $account->name => null]" />
@endsection

@section('actions')
    @unless ($account->isArchived())
        <a class="button primary" href="{{ route('imports.create', ['account' => $account->id]) }}">Import a statement</a>
        <a class="button secondary" href="{{ route('transactions.create', ['account' => $account->id]) }}">Add a transaction</a>
    @endunless
    <a class="button secondary" href="{{ route('accounts.edit', $account) }}">Edit account</a>
@endsection

@section('content')
    @php
        $back = request()->fullUrl();
        $query = array_filter(['month' => request()->query('month'), 'q' => $search !== '' ? $search : null, 'uncategorized' => $uncategorized ? 1 : null, 'on' => $on]);
    @endphp
    <div class="stack-lg">
        @include('partials.status')
        @include('partials.rule-offer')

        @if ($account->isArchived())
            <div class="notice warning" role="status">
                <strong>Archived on {{ Show::day($account->archived_at) }}</strong>
                It is left out of your lists and totals. Restore it from <a href="{{ route('accounts.edit', $account) }}">Edit account</a> to add to it again.
            </div>
        @endif

        <p class="muted">{{ implode(' · ', array_filter([$account->kind->label(), $account->institution, $account->last_four === null ? null : 'ending '.$account->last_four, 'opening balance '.$account->openingBalance()->format().' on '.Show::day($account->opening_date)])) }}</p>

        <section class="stat-strip" aria-label="{{ $account->name }} at a glance">
            <div><p>Balance today</p><strong class="amount">{{ $balanceToday->format() }}</strong><small>{{ Show::day($today) }}</small></div>
            <div><p>Money in, {{ $flowMonth->format('F') }}</p><strong class="amount">{{ $flow['in']->formatSigned() }}</strong><small>Transfers included</small></div>
            <div><p>Money out, {{ $flowMonth->format('F') }}</p><strong class="amount">{{ $flow['out']->formatSigned() }}</strong><small>Transfers included</small></div>
            <div><p>Last import</p>
                @if ($lastImport === null)
                    <strong>None</strong><small>Typed in, no imports</small>
                @else
                    <strong>{{ ucfirst(Show::relativeDay($lastImport->imported_at)) }}</strong><small><a href="{{ route('imports.show', $lastImport) }}">{{ $lastImport->imported_at->setTimezone(config('app.timezone'))->format('g:i A') }}, {{ $lastImportAdded }} added</a></small>
                @endif
            </div>
        </section>

        <div class="grid-2">
            <section class="panel" aria-labelledby="asof-title">
                <div class="panel-heading"><div><p class="eyebrow">Any date</p><h2 id="asof-title">Balance on a date</h2></div></div>
                <form class="stack" method="get" action="{{ route('accounts.show', $account) }}" novalidate>
                    @foreach (array_diff_key($query, ['on' => true]) as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <div class="filters">
                        <div class="field">
                            <label for="asof-date">At the end of</label>
                            <input id="asof-date" name="on" type="date" value="{{ $on ?? Show::iso($account->opening_date) }}">
                        </div>
                        <div class="filter-actions"><button type="submit" class="button secondary">Show the balance</button></div>
                    </div>
                    @if ($on !== null)
                        @if ($balanceOn === null)
                            <p>There is no balance for {{ Show::day($on) }}: it is before the opening date, {{ Show::day($account->opening_date) }}.</p>
                        @else
                            <p><strong class="amount">{{ $balanceOn->format() }}</strong> at the end of {{ Show::day($on) }}: the opening balance plus every transaction up to and including that day.</p>
                        @endif
                    @else
                        <p class="muted">Choose a day: the balance is the opening balance plus every transaction up to and including that day.</p>
                    @endif
                </form>
            </section>

            <section class="panel" aria-labelledby="imports-title">
                <div class="panel-heading"><div><p class="eyebrow">Imports</p><h2 id="imports-title">Bank files for this account</h2></div></div>
                <dl class="facts">
                    <dt>Last import</dt>
                    <dd>
                        @if ($lastImport === null)
                            None yet.
                        @else
                            <a href="{{ route('imports.show', $lastImport) }}">{{ $lastImport->file_name }}</a>, {{ Show::relativeAt($lastImport->imported_at) }}: {{ $lastImport->added_count }} added{{ $lastImport->skipped_count > 0 ? ', '.Show::count($lastImport->skipped_count, 'possible duplicate').' skipped' : '' }}{{ $lastImport->unreadable_count > 0 ? ', '.Show::count($lastImport->unreadable_count, 'row').' not read' : '' }}
                        @endif
                    </dd>
                    <dt>CSV columns</dt><dd>@include('partials.csv-columns', ['columns' => $csvColumns, 'savedAt' => $csvSavedAt])</dd>
                    <dt>OFX bank ids</dt>
                    <dd>
                        @forelse ($ofxIds as $ids)
                            {{ $ids->institution_id === null ? 'Account' : 'Institution '.$ids->institution_id.', account' }} ending {{ $ids->last_four ?? '(no number)' }}, remembered on {{ Show::day($ids->remembered_at) }}.@if (! $loop->last)<br>@endif
                        @empty
                            None yet. An OFX or QFX file for this account is matched the first time you choose it.
                        @endforelse
                    </dd>
                </dl>
            </section>
        </div>

        <section class="panel" aria-labelledby="txns-title">
            <div class="panel-heading"><div><p class="eyebrow">{{ $month === null ? 'All months' : ($months[$month] ?? Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y')) }}</p><h2 id="txns-title">Transactions</h2></div></div>

            <form class="filters" method="get" action="{{ route('accounts.show', $account) }}" novalidate>
                @if ($on !== null)
                    <input type="hidden" name="on" value="{{ $on }}">
                @endif
                <div class="field">
                    <label for="acct-month">Month</label>
                    <select id="acct-month" name="month">
                        @if ($month !== null && ! isset($months[$month]))
                            <option value="{{ $month }}" selected>{{ Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y') }}</option>
                        @endif
                        @foreach ($months as $key => $label)
                            <option value="{{ $key }}" @selected($month === $key)>{{ $label }}</option>
                        @endforeach
                        <option value="all" @selected($month === null)>All months</option>
                    </select>
                </div>
                <div class="field">
                    <label for="acct-search">Search</label>
                    <input id="acct-search" name="q" type="search" value="{{ $search }}" placeholder="Payee, memo or amount">
                </div>
                <div class="filter-actions">
                    <label class="choice"><input type="checkbox" name="uncategorized" value="1" @checked($uncategorized)><span>Only uncategorized ({{ $needCategory }})</span></label>
                    <button type="submit" class="button secondary">Show</button>
                </div>
            </form>

            @if ($rows === [])
                <x-empty-state illustration="no-results" title="No transactions to show" :plain="true">{{ $total === 0 && $month === null && $search === '' && ! $uncategorized ? 'Import a statement, or add a transaction by hand.' : 'Nothing matches these filters.' }}</x-empty-state>
            @else
                @include('partials.bulk-bar', ['id' => 'bulk-account', 'categories' => $categories, 'back' => $back])

                <div class="table-wrap">
                    <table class="txn-table" data-bulk-table="bulk-account">
                        <caption class="visually-hidden">{{ $account->name }}, {{ $month === null ? 'all months' : ($months[$month] ?? $month) }}, newest first, with the balance after each</caption>
                        <thead><tr><th scope="col" class="col-select"><input type="checkbox" aria-label="Select every transaction on this page" hidden></th><th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col" class="col-category">Category</th><th scope="col" class="col-amount">Amount</th><th scope="col" class="col-balance">Balance</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @include('partials.transaction-row', ['transaction' => $row['transaction'], 'bulk' => 'bulk-account', 'balance' => $row['balance'], 'single' => true])
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @include('partials.pager', ['total' => $total, 'page' => $page, 'perPage' => $perPage, 'what' => $month === null ? '' : ' in '.($months[$month] ?? $month), 'latest' => true])
            @endif
        </section>
    </div>
@endsection

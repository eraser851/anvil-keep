@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', $account->name)
@section('heading', $account->name)

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Accounts' => route('accounts.index'), $account->name => null]" />
@endsection

@section('actions')
    @unless ($account->isArchived())
        <x-change-link class="button primary" href="{{ route('imports.create', ['account' => $account->id]) }}">Import a statement</x-change-link>
        <x-change-link class="button secondary" href="{{ route('transactions.create', ['account' => $account->id]) }}">Add a transaction</x-change-link>
        @if ($openReconciliation !== null)
            <a class="button secondary" href="{{ route('reconciliations.show', $openReconciliation) }}">{{ Gate::allows('change-household') ? 'Resume reconciling' : 'The unfinished reconciliation' }}</a>
        @else
            <x-change-link class="button secondary" href="{{ route('reconcile.create', ['account' => $account->id]) }}">{{ $statements === [] ? 'Reconcile' : 'Reconcile the next statement' }}</x-change-link>
        @endif
    @endunless
    @if ($account->kind->isInvestment() && ! $account->isArchived())
        <x-change-link class="button secondary" href="{{ route('plan.investments.activity.create', ['account' => $account->id]) }}">Add investment activity</x-change-link>
        <a class="button secondary" href="{{ route('plan.investments.activity', ['account' => $account->id]) }}">Its activity</a>
    @endif
    <x-change-link class="button secondary" href="{{ route('accounts.edit', $account) }}">Edit account</x-change-link>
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
                It is left out of your lists and totals. @can('change-household')Restore it from <x-change-link href="{{ route('accounts.edit', $account) }}">Edit account</x-change-link> to add to it again.@endcan
            </div>
        @endif

        @if ($openReconciliation !== null)
            <div class="notice warning" role="status">
                <strong>A reconciliation isn't finished.</strong>
                The statement of {{ Show::day($openReconciliation->statement_date) }}, {{ $openReconciliation->closingBalance()->format() }}: {{ $openFigures->tickedCount }} of {{ $openFigures->listed }} ticked, a difference of {{ $openFigures->difference()->format() }}, last worked on {{ Show::moment($openWorked) }}.
                <a href="{{ route('reconciliations.show', $openReconciliation) }}">{{ Gate::allows('change-household') ? 'Resume' : 'See it' }}</a> @can('change-household')· <a href="{{ route('reconciliations.show', [$openReconciliation, 'restart' => 1]) }}#start-again">Start again</a>@endcan
            </div>
        @endif

        @foreach ($changedStatements as $changed)
            @php $r = $changed['reconciliation']; @endphp
            <div class="notice warning" role="status">
                <strong>A reconciled statement changed.</strong>
                The statement of {{ Show::day($r->statement_date) }} @if ($changed['off']->isZero())was changed on {{ Show::moment($r->changed_at) }}, after you were asked. It still adds up, but check it.@else no longer adds up: a transaction on it changed on {{ Show::moment($r->changed_at) }}, after you were asked. The statement is now off by {{ $changed['off']->abs()->format() }}.@endif
                @if ($r->changed_transaction_id !== null && App\Models\Transaction::query()->whereKey($r->changed_transaction_id)->exists())
                    <a href="{{ route('transactions.edit', $r->changed_transaction_id) }}">See the change</a> ·
                @endif
                @if ($openReconciliation === null)
                    @can('change-household')
                    <form class="inline" method="post" action="{{ route('reconciliations.reopen', $r) }}">@csrf<button type="submit" class="link-button">Reconcile it again</button></form>
                    @endcan
                @endif
            </div>
        @endforeach

        <p class="muted">{{ implode(' · ', array_filter([$account->kind->label(), $account->institution, $account->last_four === null ? null : 'ending '.$account->last_four, 'opening balance '.$account->openingBalance()->format().' on '.Show::day($account->opening_date)])) }}</p>
        @unless ($account->isArchived())
            {{-- Keep 0.4 (X5, X8): its cash-flow switch and cushion. --}}
            <p class="muted small">Cash flow: {{ App\Plan\CashFlow\CashFlow::includes($account) ? 'counted, with a cushion of '.App\Money\Money::ofMinor($account->cushion_minor ?? 0)->format().(App\Plan\CashFlow\CashFlow::warns($account) ? ' and its warning on' : ' and its warning off') : 'not counted' }}. @if (App\Plan\CashFlow\CashFlow::includes($account))<a href="{{ route('cash-flow', ['account' => $account->id]) }}">See its cash flow</a>@else<x-change-link href="{{ route('cash-flow.choose') }}">Choose the accounts counted</x-change-link>@endif</p>
        @endunless

        <section class="stat-strip" aria-label="{{ $account->name }} at a glance">
            <div><p>Balance today</p><strong class="amount">{{ $balanceToday->format() }}</strong><small class="stat-note">{{ Show::day($today) }}</small></div>
            <div><p>Money in, {{ $flowMonth->format('F') }}</p><strong class="amount">{{ $flow['in']->formatSigned() }}</strong><small class="stat-note">Transfers included</small></div>
            <div><p>Money out, {{ $flowMonth->format('F') }}</p><strong class="amount">{{ $flow['out']->formatSigned() }}</strong><small class="stat-note">Transfers included</small></div>
            <div><p>Last import</p>
                @if ($lastImport === null)
                    <strong class="word">None</strong><small class="stat-note">Typed in, no imports</small>
                @else
                    <strong class="word">{{ ucfirst(Show::relativeDay($lastImport->imported_at)) }}</strong><small class="stat-note"><a href="{{ route('imports.show', $lastImport) }}">{{ $lastImport->imported_at->setTimezone(config('app.timezone'))->format('g:i A') }}, {{ $lastImportAdded }} added</a></small>
                @endif
            </div>
        </section>

        @if ($debt !== null)
            @include('plan.debt-account', ['debt' => $debt])
        @endif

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

        @if ($statements !== [])
            <section class="panel" aria-labelledby="stmts-title">
                <div class="panel-heading"><div><p class="eyebrow">{{ $account->name }}</p><h2 id="stmts-title">Statements reconciled</h2><p class="muted small">Reconciled to {{ Show::day($statements[0]['reconciliation']->statement_date) }}, at {{ $statements[0]['reconciliation']->closingBalance()->format() }}. {{ Show::count($notReconciled, 'transaction') }} not reconciled yet. Each statement starts where the one before ended.</p></div></div>
                <div class="table-wrap">
                    <table class="stack-table">
                        <caption class="visually-hidden">{{ $account->name }}: each statement reconciled, newest first</caption>
                        <thead><tr><th scope="col">Statement</th><th scope="col" class="numeric">Closing balance</th><th scope="col" class="numeric">Transactions</th><th scope="col">Reconciled</th></tr></thead>
                        <tbody>
                            @foreach ($statements as $row)
                                @php $r = $row['reconciliation']; @endphp
                                <tr>
                                    <td data-label="Statement">{{ Show::day($r->statement_date) }}@if ($r->isChangedSince()) <span class="status chip accent">Changed since</span>@endif</td>
                                    <td class="numeric" data-label="Closing balance"><span class="amount">{{ $r->closingBalance()->format() }}</span></td>
                                    <td class="numeric" data-label="Transactions">{{ $row['count'] }}</td>
                                    <td data-label="Reconciled"><time datetime="{{ $r->finished_at?->toIso8601String() }}">{{ Show::shortDay($r->finished_at?->setTimezone(config('app.timezone'))) }}</time></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($reconcileHistory !== [])
            <section class="panel" aria-labelledby="rhist-title">
                <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="rhist-title">Reconciling {{ $account->name }}</h2><p class="muted small">Newest first.</p></div></div>
                <ol class="history">
                    @foreach ($reconcileHistory as $item)
                        <li>
                            <p class="when"><time datetime="{{ $item['when']->toIso8601String() }}">{{ Show::moment($item['when']) }}</time>@if ($item['who'] !== null) · {{ $item['who'] }}@endif</p>
                            <p>{{ $item['text'] }}</p>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif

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
                <x-empty-state illustration="no-results" title="No transactions to show" :plain="true">{{ $total === 0 && $month === null && $search === '' && ! $uncategorized ? (Gate::allows('change-household') ? 'Import a statement, or add a transaction by hand.' : 'This account has none yet.') : 'Nothing matches these filters.' }}</x-empty-state>
            @else
                @include('partials.bulk-bar', ['id' => 'bulk-account', 'categories' => $categories, 'back' => $back])

                <div class="table-wrap">
                    <table class="txn-table" data-bulk-table="bulk-account">
                        <caption class="visually-hidden">{{ $account->name }}, {{ $month === null ? 'all months' : ($months[$month] ?? $month) }}, newest first, with the balance after each</caption>
                        <thead><tr>@can('change-household')<th scope="col" class="col-select"><input type="checkbox" aria-label="Select every transaction on this page" hidden></th>@endcan<th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col" class="col-category">Category</th><th scope="col" class="col-amount">Amount</th><th scope="col" class="col-balance">Balance</th></tr></thead>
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
    @if ($account->kind->isInvestment())
        @include('partials.advice-foot')
    @endif
@endsection

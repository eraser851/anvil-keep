@extends('anvil-ui::layouts.app')

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Home')
@section('eyebrow', 'Home')
@section('heading', $household['name'] ?? config('anvil.name'))

@if ($home !== null)
    @section('actions')
        <x-change-link class="button primary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
        <x-change-link class="button secondary" href="{{ route('accounts.create') }}">Add an account</x-change-link>
    @endsection
@endif

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        {{-- Only the owner is reminded, and only while backups need something (see HomeController). --}}
        @include('anvil-platform::partials.backup-reminder', ['reminder' => $backupReminder])

        @if ($home === null)
            <x-empty-state illustration="first-run" title="Welcome to Anvil Keep" viewer="There is no account yet. Balances, budgets and bills show here once someone who can change the household adds one.">
                Start with the account you use most: add it, then import a statement you downloaded from your bank.@if ($canSample) Or look around first with a made-up household.@endif
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('accounts.create') }}">Add your first account</x-change-link>
                    <x-change-link class="button secondary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
                </x-slot:actions>
            </x-empty-state>

            @if ($canSample)
                <section class="panel stack" aria-labelledby="sample-title">
                    <div class="panel-heading"><div><h2 id="sample-title">Sample data</h2></div></div>
                    <p>Twelve months of the Moreno household: accounts, a budget with rollover, rules, bills and subscriptions. Every page says <q>Sample data</q> while it's here, and it is removed in one step. Adding an account or importing asks you to remove it first, so it never mixes with yours.</p>
                    <form method="post" action="{{ route('sample.store') }}">
                        @csrf
                        <div class="form-actions"><button type="submit" class="button secondary">Look around with sample data</button></div>
                    </form>
                </section>
            @endif

            <p class="muted small">Keep never connects to your bank. It reads only the files you choose.</p>

            <x-privacy-promise :data-dir="$dataDir" />
        @else
            {{-- Keep 0.3 (WM13): what needs doing first, then the figures, then six months in and out. --}}
            <section class="panel todo-panel" aria-labelledby="todo-title">
                <div class="panel-heading"><div><p class="eyebrow">Today, {{ Show::monthDay($today) }}</p><h2 id="todo-title">What needs doing</h2></div></div>
                @if ($todo === [])
                    <p class="muted">Nothing needs doing today.</p>
                @else
                    @php
                        // With more than four bills not seen yet, the first three show and the rest open in place.
                        $unseen = array_keys(array_filter($todo, fn ($item) => $item['href'] === route('bills.index')));
                        $folded = count($unseen) > 4 ? array_slice($unseen, 3) : [];
                    @endphp
                    <ul class="todo">
                        @foreach ($todo as $i => $item)
                            @if ($folded !== [] && $i === $folded[0])
                                <li class="todo-more"><details><summary>{{ count($folded) }} more not seen yet</summary><ul class="todo">
                            @endif
                            <li><span class="what"><a href="{{ $item['href'] }}">{{ $item['what'] }}</a></span><span class="muted">{{ $item['detail'] }}</span></li>
                            @if ($folded !== [] && $i === end($folded))
                                </ul></details></li>
                            @endif
                        @endforeach
                    </ul>
                @endif
            </section>

            @if ($whoseChoices !== [])
                <div class="stack-sm">
                    @include('partials.whose', ['route' => 'home', 'more' => 'What needs doing, the budget and the bills are the household\'s.'])
                </div>
            @endif

            <section class="stat-strip" aria-label="Where you stand today">
                <div><p>Cash</p><strong class="amount">{{ $home->cash->format() }}</strong><small class="stat-note">Checking, savings and cash</small></div>
                <div><p>Credit cards</p><strong class="amount">{{ $home->credit->format() }}</strong><small class="stat-note">{{ $home->cardsOwed === 0 ? 'Nothing owed on cards' : 'Owed on '.Show::count($home->cardsOwed, 'card') }}</small></div>
                @if ($home->investmentAccounts > 0)
                    {{-- Keep 0.5 (step 12, mockup home): the investment accounts, each its cash plus its holdings. No "not advice" line on Home. --}}
                    <div><p>Investments</p><strong class="amount">{{ $home->investments->format() }}</strong><small class="stat-note">{{ Show::count($home->investmentAccounts, 'account') }}, cash and holdings</small></div>
                @endif
                <div><p>Net worth</p><strong class="amount">{{ $home->net->format() }}</strong><small class="stat-note">You own {{ $home->own->format() }} and owe {{ $home->owe->format() }}</small></div>
            </section>

            @if ($six !== null)
                <section class="panel" aria-labelledby="six-title">
                    <div class="panel-heading"><div><h2 id="six-title">Money in and out</h2></div><a href="{{ route('reports.in-out', $whoseQuery) }}">Open the report</a></div>
                    @include('reports.chart-in-out', ['chart' => $six['chart'], 'id' => 'home-chart', 'partial' => $six['report']->partial, 'caption' => new Illuminate\Support\HtmlString('Transfers between your accounts are left out. The table is in <a href="'.e(route('reports.in-out', $whoseQuery)).'">Reports</a>.')])
                </section>
            @endif

            <div class="grid-2">
                <section class="panel" aria-labelledby="bud-title">
                    <div class="panel-heading"><div><h2 id="bud-title">{{ Month::name($month) }}'s budget</h2></div><a href="{{ route('budget') }}">Open the budget</a></div>
                    @if ($budget !== null && $budget->budgeted)
                        @php $over = $budget->over(); @endphp
                        <p><strong class="amount">{{ $budget->totalSpent->format() }}</strong> spent of <strong class="amount">{{ $budget->totalBudgeted->format() }}</strong> budgeted<x-meter :spent="$budget->totalSpent" :available="$budget->totalBudgeted" /></p>
                        <p class="muted small">{{ $budget->totalLeft->format() }} left, with what rolled over from {{ Month::name(Month::previous($month)) }}. Spending in categories with no amount, and what needs a category, isn't in these figures.</p>
                        @if ($budgetSpentBy !== null)
                            <p><strong class="amount">{{ $budgetSpentBy->format() }}</strong> of the spending is from {{ $whose->accountsOf() }}.</p>
                        @endif
                        @if ($over !== [])
                            <p>Over: @foreach ($over as $line)<a href="{{ route('budget.category', [$line->category, 'month' => $month]) }}">{{ $line->category->label() }}</a>, by {{ $line->left->abs()->format() }}{{ $loop->last ? '.' : '; ' }}@endforeach</p>
                        @else
                            <p>No category is over.</p>
                        @endif
                    @else
                        <p class="muted">No budget for {{ Month::label($month) }} yet.</p>
                        <p><x-change-link href="{{ route('budget.setup', ['month' => $month]) }}">Set up a budget</x-change-link></p>
                    @endif
                </section>

                <section class="panel" aria-labelledby="due-title">
                    <div class="panel-heading"><div><h2 id="due-title">Due in the next 7 days</h2></div><a href="{{ route('bills.index') }}">All bills</a></div>
                    @if ($week === [])
                        <p class="muted">Nothing due in the next 7 days.</p>
                    @else
                        <ul class="due-list">
                            @foreach ($week as $entry)
                                <li><span><time datetime="{{ Show::iso($entry['date']) }}">{{ Show::monthDay($entry['date']) }}</time>, {{ $entry['item']->name }}@if ($entry['item']->isTransfer()) <span class="meta">Transfer</span>@endif</span><span class="amount">@include('bills.expected', ['item' => $entry['item']])</span></li>
                            @endforeach
                        </ul>
                    @endif
                    @foreach ($income as $entry)
                        <p class="muted small">{{ $entry['item']->category?->name ?? $entry['item']->name }} expected {{ Show::monthDay($entry['date']) }}: @include('bills.expected', ['item' => $entry['item']])</p>
                    @endforeach
                </section>
            </div>

            <section class="panel" aria-labelledby="accounts-title">
                <div class="panel-heading"><div><h2 id="accounts-title">{{ $whose->isEveryone() ? 'Your accounts' : Str::ucfirst($whose->accountsOf()) }}</h2></div><a href="{{ route('accounts.index', $whoseQuery) }}">All accounts</a></div>
                @if ($home->groups === [])
                    <p>{{ $whose->label }} has no accounts of their own.</p>
                @else
                <div class="table-wrap">
                    <table class="balances quiet-head">
                        <caption class="visually-hidden">Each account's balance today, by kind</caption>
                        <thead><tr><th scope="col">Account</th><th scope="col" class="numeric">Balance today</th></tr></thead>
                        @foreach ($home->groups as $group)
                            <tbody>
                                <tr class="group-row"><th scope="rowgroup">{{ $group->label }}</th><td class="numeric amount">{{ $group->total->format() }}</td></tr>
                                @foreach ($group->accounts as $row)
                                    <tr>
                                        <td>
                                            <a class="account-name" href="{{ route('accounts.show', $row['account']) }}">{{ $row['account']->name }}</a>
                                            @include('partials.account-meta', ['account' => $row['account'], 'lastImport' => $lastImports[$row['account']->id] ?? null])
                                            @isset($row['holdings'])<span class="meta">Cash {{ $row['cash']->format() }}, holdings {{ $row['holdings']->format() }}</span>@endisset
                                        </td>
                                        <td class="numeric amount">{{ $row['balance']->format() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
                @endif
                @if ($home->investmentAccounts > 0)
                    <p class="muted small">An investment account's balance is its cash plus its holdings at the latest prices on or before the day; one never priced counts at cost. Tax-advantaged accounts count fully: Keep doesn't estimate tax.</p>
                @endif
                <p class="muted small">
                    Balances as of today, {{ Show::day($today) }}.
                    @if ($latest !== null)
                        Last import: <a href="{{ route('imports.show', $latest) }}">{{ $latest->file_name }}</a> into {{ $imports->accountNames($latest) }}, {{ Show::relativeAt($latest->imported_at) }}.
                    @endif
                    <a href="{{ route('imports.index') }}">All imports</a>
                </p>
            </section>

            <x-privacy-promise :data-dir="$dataDir" />
        @endif
    </div>
@endsection

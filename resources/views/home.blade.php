@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Home')
@section('eyebrow', 'Home')
@section('heading', $household['name'] ?? config('anvil.name'))

@if ($home !== null)
    @section('actions')
        <a class="button primary" href="{{ route('imports.create') }}">Import a statement</a>
        <a class="button secondary" href="{{ route('accounts.create') }}">Add an account</a>
    @endsection
@endif

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        {{-- Only the owner is reminded, and only while backups need something (see HomeController). --}}
        @include('anvil-platform::partials.backup-reminder', ['reminder' => $backupReminder])

        @if ($home === null)
            <section class="panel stack" aria-labelledby="start-title">
                <div class="stack-sm"><p class="eyebrow">Start here</p><h2 id="start-title">Add the accounts you want to keep track of</h2></div>
                <p class="lead">Keep adds up your money from the accounts you add: checking, savings, credit cards, cash and loans. Then you bring in what happened, by importing a statement you downloaded from your bank, or by typing it in.</p>
                <ol class="stack-sm">
                    <li><strong>Add an account:</strong> its name, its kind, and what was in it on a day you choose.</li>
                    <li><strong>Import a statement</strong> (OFX, QFX or CSV) from your bank's website, or add transactions by hand.</li>
                    <li><strong>Give each transaction a category,</strong> one at a time or many at once.</li>
                </ol>
                <div class="form-actions">
                    <a class="button primary" href="{{ route('accounts.create') }}">Add your first account</a>
                    <a class="button secondary" href="{{ route('imports.create') }}">Import a statement</a>
                </div>
                <p class="muted small">Nothing is added for you: there is no sample data, and Keep never connects to your bank. It reads only the files you choose.</p>
            </section>

            <x-privacy-promise :data-dir="$dataDir" />
        @else
            <section class="stat-strip" aria-label="Where you stand today">
                <div><p>Cash</p><strong class="amount">{{ $home->cash->format() }}</strong><small>Checking, savings and cash</small></div>
                <div><p>Credit cards</p><strong class="amount">{{ $home->credit->format() }}</strong><small>{{ $home->cardsOwed === 0 ? 'Nothing owed on cards' : 'Owed on '.Show::count($home->cardsOwed, 'card') }}</small></div>
                <div><p>What you own less what you owe</p><strong class="amount">{{ $home->net->format() }}</strong><small>You own {{ $home->own->format() }} and owe {{ $home->owe->format() }}</small></div>
                <div><p>Need a category</p><strong>{{ number_format($home->needCategory) }}</strong><small>@if ($home->needCategory > 0)<a href="{{ route('spending', ['category' => 'none', 'month' => 'all']) }}">Show them</a>@else All sorted @endif</small></div>
            </section>

            <section class="panel" aria-labelledby="accounts-title">
                <div class="panel-heading"><div><p class="eyebrow">Accounts</p><h2 id="accounts-title">Your accounts</h2></div><a href="{{ route('accounts.index') }}">All accounts</a></div>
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
                                        </td>
                                        <td class="numeric amount">{{ $row['balance']->format() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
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

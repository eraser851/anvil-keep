@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Accounts')
@section('eyebrow', 'Spending')
@section('heading', 'Accounts')

@section('actions')
    <x-change-link class="button primary" href="{{ route('accounts.create') }}">Add an account</x-change-link>
@endsection

{{-- Keep 0.5 (step 12, mockup accounts): an investment account's balance is its cash plus its holdings, both shown; the "not advice" line at the foot once there is one. --}}
@php $hasInvestments = collect($groups)->flatMap(fn ($g) => $g->accounts)->contains(fn ($row) => isset($row['holdings'])); @endphp

@section('content')
    @include('partials.spending-tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($whoseChoices !== [] && ($groups !== [] || ! $whose->isEveryone()))
            @include('accounts.by-whose')
        @elseif ($groups === [])
            <x-empty-state illustration="accounts" title="No accounts yet">
                Add each account you want to follow: checking, savings, a card, cash, a loan. Its balance starts from the day you choose.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('accounts.create') }}">Add an account</x-change-link>
                    <x-change-link href="{{ route('imports.create') }}">Import a statement instead</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-labelledby="list-title">
                <div class="panel-heading"><div><h2 id="list-title">Your accounts by kind</h2><p class="muted small">Balances as of today, {{ Show::day($today) }}. Credit cards and loans show what you owe as a minus amount.</p></div></div>
                <div class="table-wrap">
                    <table class="balances stack-table">
                        <caption class="visually-hidden">Accounts by kind, with each balance today</caption>
                        <thead><tr><th scope="col">Account</th><th scope="col">Last import</th><th scope="col" class="numeric">Transactions</th><th scope="col" class="numeric">Balance today</th></tr></thead>
                        @foreach ($groups as $group)
                            <tbody>
                                <tr class="group-row"><th scope="rowgroup" colspan="3">{{ $group->label }}</th><td class="numeric amount main-amount">{{ $group->total->format() }}</td></tr>
                                @foreach ($group->accounts as $row)
                                    @php $account = $row['account']; @endphp
                                    <tr>
                                        <td><a class="account-name" href="{{ route('accounts.show', $account) }}">{{ $account->name }}</a>@include('partials.account-meta', ['account' => $account, 'lastImport' => null])</td>
                                        <td data-label="Last import">{{ isset($lastImports[$account->id]) ? Show::relativeMoment($lastImports[$account->id]) : 'Typed in, no imports' }}</td>
                                        <td class="numeric" data-label="Transactions">{{ number_format($counts[$account->id] ?? 0) }}</td>
                                        <td class="numeric amount main-amount" data-label="Balance">{{ $row['balance']->format() }}@isset($row['holdings'])<span class="label-note">Cash {{ $row['cash']->format() }}, holdings {{ $row['holdings']->format() }}</span>@endisset</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
                @if ($hasInvestments)
                    <p class="muted small">An investment account has two parts: its cash, a ledger like any account's, and its holdings, at the latest prices on or before today (one never priced at cost). Its balance here is the two together; <a href="{{ route('plan.investments') }}">Holdings</a> shows what each one holds.</p>
                @endif
            </section>
        @endif

        @if ($archived->isNotEmpty())
            <details class="disclosure">
                <summary>Archived accounts ({{ $archived->count() }})</summary>
                <div class="stack">
                    <p class="muted">Archived accounts keep their transactions, which still count in the months they happened. They are left out of your lists and of today's totals, and can be restored at any time. An account that holds transactions is archived, never deleted.</p>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">Archived accounts</caption>
                            <thead><tr><th scope="col">Account</th><th scope="col">Archived on</th><th scope="col" class="numeric">Transactions</th><th scope="col" class="numeric">Balance</th><th scope="col"><span class="visually-hidden">Restore</span></th></tr></thead>
                            <tbody>
                                @foreach ($archived as $account)
                                    <tr>
                                        <td><a class="account-name" href="{{ route('accounts.show', $account) }}">{{ $account->name }}</a>@include('partials.account-meta', ['account' => $account, 'lastImport' => null, 'kind' => true])</td>
                                        <td data-label="Archived on">{{ Show::shortDay($account->archived_at) }}</td>
                                        <td class="numeric" data-label="Transactions">{{ number_format($counts[$account->id] ?? 0) }}</td>
                                        <td class="numeric amount main-amount" data-label="Balance">{{ $archivedBalances[$account->id]->format() }}</td>
                                        <td class="actions-cell">
                                            <div class="row-actions">
                                                @can('change-household')
                                                <form method="post" action="{{ route('accounts.restore', $account) }}">
                                                    @csrf
                                                    <button type="submit" class="button secondary small">Restore</button>
                                                </form>
                                                @endcan
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>
        @endif
    </div>
    @if ($hasInvestments)
        @include('partials.advice-foot')
    @endif
@endsection

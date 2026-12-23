@extends('anvil-ui::layouts.app')

{{--
    Plan › Cash flow with no account included, or choosing them (Keep 0.4, X5; mockup
    XM16): checking and cash count unless switched off; savings, cards, loans and others
    only when switched on; archived accounts never.
--}}

@use('App\Plan\CashFlow\CashFlow')

@section('title', 'Cash flow')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($accounts->filter(fn ($a) => CashFlow::includes($a))->isEmpty())
            <x-empty-state illustration="accounts" title="Choose the accounts you pay from">
                Cash flow projects the accounts you pay bills from. Checking and cash accounts are counted unless you switch them off; savings, cards, loans and others only if you switch them on.
                @if ($accounts->isEmpty())
                    <x-slot:actions><x-change-link class="button primary" href="{{ route('accounts.create') }}">Add an account</x-change-link></x-slot:actions>
                @endif
            </x-empty-state>
        @endif

        @if ($accounts->isNotEmpty())
            @can('change-household')
            <section class="panel" aria-labelledby="cf-choose">
                <div class="panel-heading"><div><p class="eyebrow">Cash flow</p><h2 id="cf-choose">Accounts counted</h2><p class="muted small">Archived accounts are never counted.</p></div></div>
                <form method="post" action="{{ route('cash-flow.accounts') }}" class="stack">
                    @csrf
                    <fieldset class="choice-list">
                        <legend>Count in cash flow</legend>
                        @foreach ($accounts as $account)
                            <label class="choice"><input type="checkbox" name="in_cash_flow[]" value="{{ $account->id }}" @checked(CashFlow::includes($account))><span>{{ $account->name }} <span class="muted">{{ ($balances[$account->id] ?? App\Money\Money::zero())->format() }}</span></span></label>
                        @endforeach
                    </fieldset>
                    <div class="form-actions"><button type="submit" class="button primary">Save</button></div>
                </form>
            </section>
            @endcan
        @endif
    </div>
@endsection

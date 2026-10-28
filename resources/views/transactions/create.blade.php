@extends('anvil-ui::layouts.app')

@section('title', 'Add a transaction')
@section('heading', 'Add a transaction')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Add a transaction' => null]" />
@endsection

@section('content')
    <div class="stack-lg narrow">
        @include('partials.status')

        @include('transactions.kind-tabs')

        @if ($accounts->isEmpty())
            <x-empty-state illustration="accounts" title="Add an account first">
                A transaction belongs to one of your accounts.
                <x-slot:actions>
                    <a class="button primary" href="{{ route('accounts.create') }}">Add an account</a>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-label="The transaction">
                <form class="stack-lg" method="post" action="{{ route('transactions.store') }}" novalidate>
                    @csrf
                    @include('transactions.fields', ['values' => $values, 'accounts' => $accounts, 'categories' => $categories])
                    <div class="form-actions">
                        <button type="submit" class="button primary">Add transaction</button>
                        <button type="submit" class="button secondary" name="again" value="1">Add and start another</button>
                        <a href="{{ route('spending') }}">Cancel</a>
                    </div>
                </form>
            </section>
        @endif
    </div>
@endsection

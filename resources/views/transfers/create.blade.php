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

        @if ($accounts->count() < 2)
            <x-empty-state illustration="accounts" title="A transfer needs two accounts">
                It moves money between two of your own accounts.
                <x-slot:actions>
                    <a class="button primary" href="{{ route('accounts.create') }}">Add an account</a>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-label="The transfer">
                <form class="stack-lg" method="post" action="{{ route('transfers.store') }}" novalidate>
                    @csrf
                    <p>A transfer moves money between two of your own accounts. Keep records it in both, linked together, and never counts it as money in or out.</p>
                    <div class="form-grid">
                        <div class="field">
                            <label for="tr-from">From</label>
                            <select id="tr-from" name="from" @error('from') aria-invalid="true" aria-describedby="tr-from-error" @enderror>@include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['from']])</select>
                            @error('from')
                                <p class="error" id="tr-from-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="field">
                            <label for="tr-to">To</label>
                            <select id="tr-to" name="to" @error('to') aria-invalid="true" aria-describedby="tr-to-error" @enderror>@include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['to']])</select>
                            @error('to')
                                <p class="error" id="tr-to-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <x-anvil-ui::field name="date" label="Date" type="date" :value="$values['date']" required />
                        <div class="field">
                            <label for="tr-amount">Amount</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="tr-amount" name="amount" type="text" value="{{ $values['amount'] }}" placeholder="0.00" inputmode="decimal" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="tr-amount-error" @enderror></div>
                            @error('amount')
                                <p class="error" id="tr-amount-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <x-anvil-ui::field name="memo" label="Memo" :optional="true" :value="$values['memo']" autocomplete="off" maxlength="2000" />
                    </div>
                    <div class="notice info" role="note"><strong>What this adds</strong>Two linked transactions on the same day: the amount as money out of the From account, and the same amount as money in to the To account.</div>
                    <div class="form-actions">
                        <button type="submit" class="button primary">Add transfer</button>
                        <a href="{{ route('spending') }}">Cancel</a>
                    </div>
                </form>
            </section>
        @endif
    </div>
@endsection

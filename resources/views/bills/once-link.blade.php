@extends('anvil-ui::layouts.app')

{{--
    Linking a one-time item to the transaction that paid it (Keep 0.4, X9): once linked
    it is done and leaves cash flow; linked to none, it is expected again.
--}}

@use('App\Support\Show')

@section('title', 'Link the payment')
@section('heading', $planned->name)

@section('eyebrow')
    <x-crumbs :trail="['Budget' => route('budget'), 'Bills' => route('bills.index'), $planned->name => null]" />
@endsection

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $planned->amount()->formatSigned() }} expected on {{ Show::shortDay($planned->date) }} in {{ $planned->account->name }}.@if ($planned->isDone()) Done: linked to its payment.@endif</p>

        <section class="panel stack" aria-labelledby="link-title">
            <div class="panel-heading"><div><h2 id="link-title">The transaction that paid it</h2><p class="muted small">{{ $planned->account->name }}, {{ Show::shortDay($from) }} to {{ Show::shortDay($to) }}, {{ $planned->amount_minor < 0 ? 'money out' : 'money in' }}; those within 20% of {{ $planned->amount()->abs()->format() }} first.</p></div></div>
            <form method="post" action="{{ route('planned.link.store', $planned) }}" class="stack">
                @csrf
                <div class="table-wrap">
                    <table class="txn-table tick-table stack-table">
                        <caption class="visually-hidden">{{ $planned->account->name }}: transactions to choose from</caption>
                        <thead><tr><th scope="col" class="col-tick">This one</th><th scope="col">Date</th><th scope="col">Payee</th><th scope="col" class="numeric">Amount</th></tr></thead>
                        <tbody>
                            <tr><td class="col-tick"><input type="radio" name="transaction" value="" id="tx-none" @checked(! $planned->isDone()) aria-label="None: it is still expected"></td><td colspan="3"><label for="tx-none">None: it is still expected</label></td></tr>
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="col-tick"><input type="radio" name="transaction" value="{{ $row->id }}" id="tx-{{ $row->id }}" @checked($planned->transaction_id === $row->id) aria-label="Paid by {{ $row->payee }}, {{ Show::monthDay($row->date) }}, {{ $row->amount()->format() }}"></td>
                                    <td data-label="Date"><time datetime="{{ Show::iso($row->date) }}">{{ Show::monthDay($row->date) }}</time></td>
                                    <td class="row-lead" data-label="Payee"><span class="payee">{{ $row->payee }}</span></td>
                                    <td class="numeric main-amount" data-label="Amount"><span class="amount">{{ $row->amount()->format() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @error('transaction')<p class="error">{{ $message }}</p>@enderror
                <div class="form-actions"><button type="submit" class="button primary">Save</button><a href="{{ route('bills.index') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection

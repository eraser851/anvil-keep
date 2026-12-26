@extends('anvil-ui::layouts.app')

{{--
    An overdue bill in cash flow (Keep 0.4, X7; mockup XM20): it hasn't been seen, so
    cash flow assumes it tomorrow. Not yet (keep assuming it), skip this one, or it was
    paid: pick the transaction, those near its amount first.
--}}

@use('App\Support\Show')

@section('title', 'Overdue')
@section('eyebrow', 'Plan')
@section('heading', $item->name)

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        <div class="notice info" role="status">
            <strong>{{ $item->name }}, expected {{ Show::monthDay($date) }}, {{ $item->amount()->format() }}, hasn't been seen.</strong>
            Cash flow assumes it happens tomorrow ({{ Show::monthDay(App\Support\DateOnly::parse($today)->addDay()) }}), because it is overdue by {{ App\Plan\CashFlow\CashFlow::OVERDUE_DAYS }} days or less. Older ones are listed, not counted.
        </div>

        <section class="panel stack" aria-labelledby="ov-title">
            <div class="panel-heading"><div><h2 id="ov-title">What happened to it?</h2></div></div>
            <form method="post" action="{{ route('cash-flow.overdue.store', $item) }}" class="stack" novalidate>
                @csrf
                <input type="hidden" name="date" value="{{ $date }}">
                <fieldset class="choice-list">
                    <legend>Choose one</legend>
                    <label class="choice"><input type="radio" name="what" value="wait" @checked(old('what', 'wait') === 'wait')><span>Not yet: keep assuming it's tomorrow</span></label>
                    <label class="choice"><input type="radio" name="what" value="skip" @checked(old('what') === 'skip')><span>Skip this one<span class="help">{{ Show::monthDay($date) }} won't be expected; it leaves the projection.@if ($next !== null) {{ Show::monthDay($next) }} stays.@endif</span></span></label>
                    <label class="choice"><input type="radio" name="what" value="paid" @checked(old('what') === 'paid')><span>It was paid: pick the transaction<span class="help">{{ $item->account->name }} from {{ Show::monthDay($from) }} to {{ Show::monthDay($today) }}. {{ $nearCount }} within {{ $tolerance }}% of {{ $item->amount()->abs()->format() }}, shown first.</span></span></label>
                </fieldset>
                @if ($rows->isEmpty())
                    <p class="muted">No transaction in {{ $item->account->name }} the same way from {{ Show::monthDay($from) }} to {{ Show::monthDay($today) }} is free to pay it.</p>
                @else
                    <div class="table-wrap">
                        <table class="txn-table tick-table stack-table">
                            <caption class="visually-hidden">{{ $item->account->name }}, {{ Show::shortDay($from) }} to {{ Show::shortDay($today) }}: {{ $item->amount_minor < 0 ? 'money out' : 'money in' }}</caption>
                            <thead><tr><th scope="col" class="col-tick">This one</th><th scope="col">Date</th><th scope="col">Payee</th><th scope="col" class="numeric">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td class="col-tick"><input type="radio" name="paid_by" value="{{ $row->id }}" id="pb-{{ $row->id }}" @checked((string) old('paid_by') === (string) $row->id) aria-label="Paid by {{ $row->payee }}, {{ Show::monthDay($row->date) }}, {{ $row->amount()->format() }}"></td>
                                        <td data-label="Date"><time datetime="{{ Show::iso($row->date) }}">{{ Show::monthDay($row->date) }}</time></td>
                                        <td class="row-lead" data-label="Payee"><span class="payee">{{ $row->payee }}</span></td>
                                        <td class="numeric main-amount" data-label="Amount"><span class="amount">{{ $row->amount()->format() }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @error('paid_by')<p class="error">{{ $message }}</p>@enderror
                <div class="form-actions"><button type="submit" class="button primary">Save</button><a href="{{ route('cash-flow') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection

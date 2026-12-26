@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Plan › Investments › Holdings, Plan › Investments' landing page (Keep 0.5, plan section I
    and step 11, mockups YM1 to YM6): what each investment account holds on a day, with its
    value, basis and unrealized gain, and the warnings above the table: a holding never
    priced, an old price, a basis missing, and a quantity that differs from the account's
    last positions file (worked out again now). Every figure is App\Invest\Holdings'.
      empty  true when there is no investment activity yet; accounts  Holdings::accounts()
      on  Holdings::on(); date; account  the filter; notices  HoldingsController::notices()
      checks  [account id => PositionsChecks::check() + account], only those with a difference
              or too large to keep (a calm note: decision (yyy))
--}}

@section('title', 'Holdings')
@section('eyebrow', 'Plan')
@section('heading', 'Holdings')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        @if ($empty)
            <x-empty-state illustration="accounts" title="Keep track of what you own" viewer="What the household holds shows here, with its lots, value and gains, once someone who can change the household enters it.">
                Add an investment account (a brokerage, a retirement account, a crypto exchange or a wallet), then type what you hold or import your broker's activity file. Keep works out lots, value and gains from what you enter.
                <x-slot:actions>
                    @if ($accounts === [])
                        <x-change-link class="button primary" href="{{ route('accounts.create') }}">Add an investment account</x-change-link>
                        <x-change-link class="button secondary" href="{{ route('plan.investments.activity.import') }}">Import activity</x-change-link>
                    @else
                        <x-change-link class="button primary" href="{{ route('plan.investments.activity.create') }}">Add activity</x-change-link>
                        <x-change-link class="button secondary" href="{{ route('plan.investments.activity.import') }}">Import activity</x-change-link>
                        <x-change-link class="button secondary" href="{{ route('accounts.create') }}">Add an investment account</x-change-link>
                    @endif
                </x-slot:actions>
            </x-empty-state>
            @can('change-household')
                <p class="muted small">You can also change an account you already have, such as an HSA, into an investment account; its transactions stay.</p>
            @endcan
        @else
            @include('investments.holdings.filters', ['action' => route('plan.investments'), 'date' => $date, 'account' => $account, 'accounts' => $accounts])

            @foreach ($checks as $check)
                @if ($check['too_large'])
                    <div class="notice info" role="note">
                        {{ $check['account']->name }}'s last positions file, {{ $check['file_name'] }} of {{ Show::shortDay($check['date']) }}, was too large for Keep to keep its quantities to compare, so Holdings can't check them against it. Its prices were still imported.
                    </div>
                @endif
                @foreach ($check['differences'] as $d)
                    <div class="notice warning" role="note"><p>
                        @if ($d['file'] === null)
                            Keep has {{ $d['keep']->toPlainString() }} {{ $d['symbol'] }}, the file none.
                        @else
                            Keep has {{ $d['keep']?->toPlainString() ?? '0' }} {{ $d['symbol'] }}, the file {{ $d['file'] }}.
                        @endif
                        From the positions file of {{ Show::shortDay($check['date']) }} ({{ $check['file_name'] }}@if ($d['lines'] !== []), {{ count($d['lines']) === 1 ? 'line' : 'lines' }} {{ Show::list(array_map('strval', $d['lines'])) }}@endif).
                        Keep never changes a lot to match a file: look for an activity that is missing or typed differently, such as a reinvestment.
                        <span class="cluster"><a href="{{ route('plan.investments.activity', ['security' => $d['security_id']]) }}">See {{ $d['symbol'] }}'s activity</a>@can('change-household')
                        <a href="{{ route('plan.investments.activity.create') }}">Add an activity</a>
                        <a href="{{ route('plan.investments.prices.import', ['kind' => 'positions']) }}">Check another positions file</a>@endcan</span>
                    </p></div>
                @endforeach
            @endforeach

            @foreach ($notices as $n)
                @php $v = $n['value']; $q = $v->quantity->toPlainString(); @endphp
                @if ($n['kind'] === 'never_priced')
                    <div class="notice info" role="note">
                        {{ $n['name'] }} ({{ $n['symbol'] }}) has never been priced.
                        @if ($v->basisOpen === null)
                            Its {{ $q }} in {{ $n['account']->name }} have no basis either: valued at the basis that is known, {{ $v->value->format() }}, and labelled "basis missing and never priced".
                        @else
                            Its {{ $q }} in {{ $n['account']->name }} are valued at their cost, {{ $v->value->format() }}, and labelled "at cost": gain $0.00, no percent.
                        @endif
                        @can('change-household')<a href="{{ route('plan.investments.prices', ['security' => $n['security_id']]) }}">Add a price</a>@endcan
                    </div>
                @elseif ($n['kind'] === 'basis_missing')
                    <div class="notice info" role="note">
                        {{ $n['symbol'] }} in {{ $n['account']->name }} has no basis: some of its {{ $q }} came in with "basis unknown". Its value, {{ $v->value->format() }}, counts; no gain is worked out, and a sale of them will show "basis missing" and be left out of the summary's totals, counted.
                        <a href="{{ route('plan.investments.activity', ['account' => $n['account']->id, 'security' => $n['security_id']]) }}">Enter the basis</a>
                    </div>
                @else
                    <div class="notice info" role="note">
                        {{ $n['symbol'] }}'s latest price is from {{ Show::shortDay($v->priceDate) }}. Valued at {{ $v->price->format() }} each, {{ $v->value->format() }}.
                        @can('change-household')<a href="{{ route('plan.investments.prices', ['security' => $n['security_id']]) }}">Add a price for {{ Show::shortDay($date) }}</a>@endcan
                    </div>
                @endif
            @endforeach

            <section class="panel" aria-labelledby="hold-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow"><time datetime="{{ $date }}">{{ Show::day($date) }}</time></p>
                        <h2 id="hold-title">{{ $account === null || ! isset($on['accounts'][0]) ? 'Holdings by account' : 'Holdings in '.$on['accounts'][0]['account']->name }}</h2>
                        <p class="muted small">Value = the whole holding's quantity × the latest price on or before the day, rounded once to the cent. Tax-advantaged accounts count fully.</p>
                    </div>
                </div>
                @if ($on['accounts'] === [])
                    <p class="muted">No investment account was open on {{ Show::shortDay($date) }}.</p>
                @else
                    @include('investments.holdings.table', ['on' => $on, 'checks' => $checks, 'capId' => 'hold-cap', 'caption' => 'Each holding in each investment account: quantity, price and its date, value, basis, and gain or loss'])
                @endif
            </section>
        @endif
    </div>
    @include('partials.advice-foot')
@endsection

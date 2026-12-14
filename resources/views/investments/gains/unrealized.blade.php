@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Plan › Investments › Gains › Unrealized (Keep 0.5, plan section H and step 11, mockup YM36):
    the holdings table on a day, then the allocation: value by type, with the investment
    accounts' cash as its own row, as a bar drawn on the server with its sentence and its table.
    No yearly return, no comparison with an index, no target and no suggestion (Y17).
      on  Holdings::on(); date; account; accounts; allocation  Holdings::allocation() of every account
--}}

@section('title', 'Unrealized gains')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('investments.gains.tabs')
        @include('investments.holdings.filters', ['action' => route('plan.investments.gains.unrealized'), 'date' => $date, 'account' => $account, 'accounts' => $accounts])

        <section class="panel" aria-labelledby="gu-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Not sold</p>
                    <h2 id="gu-title">Unrealized gains and losses</h2>
                    <p class="muted small">Value less open basis, in dollars and as a percentage of the basis (one decimal). No yearly return and no comparison with an index.</p>
                </div>
            </div>
            @if ($on['accounts'] === [])
                <p class="muted">No investment account was open on {{ Show::shortDay($date) }}.</p>
            @else
                @include('investments.holdings.table', ['on' => $on, 'checks' => [], 'capId' => 'gu-cap', 'caption' => "Each holding's value, open basis and gain or loss, by account, with the total"])
            @endif
        </section>

        @php
            $shown = array_values(array_filter($allocation['rows'], fn ($r) => ! $r['value']->isZero()));
            $x = 0.0;
            $total = $allocation['total']->minor();
        @endphp
        <section class="panel" aria-labelledby="ga-title">
            <div class="panel-heading"><div><p class="eyebrow">Allocation</p><h2 id="ga-title">Value by type</h2></div></div>
            @if ($total <= 0)
                <p class="muted">The investment accounts held nothing on {{ Show::shortDay($date) }}.</p>
            @else
                <figure class="chart alloc-bar">
                    <p class="finding" id="alloc-s">On {{ Show::shortDay($date) }} the investment accounts held {{ $allocation['total']->format() }}: {{ Show::list(array_map(fn ($r) => mb_strtolower(explode(',', $r['label'])[0]).' '.$r['percent'].'%', $shown)) }}.</p>
                    <svg viewBox="0 0 600 24" aria-hidden="true" focusable="false">
                        @foreach ($shown as $i => $r)
                            @php $w = round(600 * $r['value']->minor() / $total, 1); @endphp
                            <rect class="seg-{{ $i + 1 }}" x="{{ $x }}" y="1" width="{{ $w }}" height="22"></rect>
                            @php $x = round($x + $w, 1); @endphp
                        @endforeach
                    </svg>
                    <ul class="alloc-key" aria-hidden="true">
                        @foreach ($shown as $i => $r)
                            <li><span class="swatch k-{{ $i + 1 }}"></span>{{ $r['label'] }}</li>
                        @endforeach
                    </ul>
                    <figcaption>No target and no suggestion: this is what the accounts held. <a href="#alloc-table">The table</a>.</figcaption>
                </figure>
                <div class="table-wrap" role="region" aria-labelledby="alloc-table" tabindex="0">
                    <table class="alloc-table report-table two-line">
                        <caption id="alloc-table">Value by type on {{ Show::shortDay($date) }}</caption>
                        <thead><tr><th scope="col">Type</th><th scope="col" class="numeric">Value</th><th scope="col" class="numeric">Of the total</th></tr></thead>
                        <tbody>
                            @foreach ($allocation['rows'] as $r)
                                <tr><th scope="row">{{ $r['label'] }}</th><td class="numeric lead-cell" data-label="Value"><span class="amount">{{ $r['value']->format() }}</span></td><td class="numeric" data-label="Of the total"><span class="pct">{{ $r['percent'] }}%</span></td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><th scope="row">The investment accounts</th><td class="numeric lead-cell" data-label="Value"><span class="amount">{{ $allocation['total']->format() }}</span></td><td class="numeric" data-label="Of the total"><span class="pct">100.0%</span></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </section>
    </div>
    @include('partials.advice-foot')
@endsection

@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Plan › Investments › Gains › Summary for a tax year (Keep 0.5, plan section H, Y14, mockup
    YM37): short-term and long-term totals of the year's pieces, tax-advantaged accounts and
    pieces whose basis is missing left out and counted, every piece in the totals, and the
    received coins listed apart. Not a tax form. It prints cleanly.
      summary  Gains::summary(); years; year
--}}

@section('title', 'Capital gains summary, '.$year)
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg gains-print">
        @include('investments.gains.wash-sales')
        @include('investments.gains.tabs')
        <p class="muted small">Tax year {{ $year }} · every investment account that isn't tax-advantaged · <strong>not a tax form</strong>: it is shaped so a preparer can compare it with your broker's year-end form, which is the authority. Any difference is your preparer's to resolve.</p>

        <form class="controls" method="get" action="{{ route('plan.investments.gains.summary') }}">
            <div class="field">
                <label for="gs-year">Tax year</label>
                <select id="gs-year" name="year">
                    @foreach ($years as $y)
                        <option value="{{ $y }}" @selected($y === $year)>{{ $y }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="button secondary">Show</button>
        </form>

        <section class="panel" aria-labelledby="gs-title">
            <div class="panel-heading">
                <div><p class="eyebrow">Tax year {{ $year }}</p><h2 id="gs-title">Short term and long term</h2></div>
                @if ($summary['counted'] !== [])
                    <a class="button secondary no-print" href="{{ route('plan.investments.gains.export', ['year' => $year, 'summary' => 1]) }}">Export as CSV</a>
                @endif
            </div>
            <div class="table-wrap" role="region" aria-labelledby="gs-cap" tabindex="0">
                <table class="report-table two-line">
                    <caption id="gs-cap" class="visually-hidden">{{ $year }} totals of net proceeds, basis and gain or loss, short term and long term</caption>
                    <thead><tr><th scope="col">Term</th><th scope="col" class="numeric">Pieces</th><th scope="col" class="numeric">Net proceeds</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">Gain or loss (− for a loss)</th></tr></thead>
                    <tbody>
                        @foreach (['short' => 'Short term', 'long' => 'Long term'] as $key => $label)
                            @php $t = $summary[$key]; @endphp
                            <tr><th scope="row">{{ $label }}</th><td class="numeric" data-label="Pieces">{{ $t['pieces'] }}</td><td class="numeric" data-label="Net proceeds"><span class="amount">{{ $t['proceeds']->format() }}</span></td><td class="numeric" data-label="Basis"><span class="amount">{{ $t['basis']->format() }}</span></td><td class="numeric lead-cell" data-label="Gain or loss"><span class="amount">{{ $t['gain']->formatSigned() }}</span></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="muted small">Short term: held one year or less; long term: sold later than one year after the day acquired (<a href="{{ route('plan.investments.gains.how') }}#gh-term">how Keep works out the term</a>).</p>
        </section>

        <section class="panel" aria-labelledby="gs-out-title">
            <div class="panel-heading"><div><p class="eyebrow">Left out, and counted</p><h2 id="gs-out-title">Not in these totals</h2></div></div>
            @if ($summary['basis_missing'] === [] && $summary['tax_advantaged'] === [])
                <p class="muted">Nothing sold in {{ $year }} is left out.</p>
            @else
                <ul>
                    @if ($summary['basis_missing'] !== [])
                        <li>{{ Show::count(count($summary['basis_missing']), 'piece') }} with {{ count($summary['basis_missing']) === 1 ? 'its' : 'their' }} basis missing: {{ Show::list(array_map(fn ($r) => $r['symbol'].', sold '.Show::monthDay($r['piece']->soldOn).', net proceeds '.$r['piece']->proceeds->format(), $summary['basis_missing'])) }}. Enter the basis to include {{ count($summary['basis_missing']) === 1 ? 'it' : 'them' }}.</li>
                    @endif
                    @if ($summary['tax_advantaged'] !== [])
                        <li>{{ Show::count(count($summary['tax_advantaged']), 'piece') }} in a tax-advantaged account: {{ Show::list(array_map(fn ($r) => $r['symbol'].' in '.$r['account']->name.', sold '.Show::monthDay($r['piece']->soldOn), $summary['tax_advantaged'])) }}. Whether and how it is taxed depends on your own situation.</li>
                    @endif
                </ul>
            @endif
        </section>

        <section class="panel" aria-labelledby="gs-pieces-title">
            <div class="panel-heading"><div><p class="eyebrow">Every piece in the totals</p><h2 id="gs-pieces-title">The pieces</h2><p class="muted small">A network fee on a transfer is a sale piece like any other.</p></div></div>
            @if ($summary['counted'] === [])
                <p class="muted">No piece sold in {{ $year }} is in the totals.</p>
            @else
                @include('investments.gains.pieces', ['rows' => $summary['counted'], 'capId' => 'gs-pieces-cap', 'caption' => $year.' sale pieces counted in the totals'])
            @endif
        </section>

        <section class="panel" aria-labelledby="gs-rec-title">
            <div class="panel-heading"><div><p class="eyebrow">Listed apart</p><h2 id="gs-rec-title">Received coins</h2></div></div>
            @if ($summary['received'] === [])
                <p class="muted">No coins were received in {{ $year }}.</p>
            @else
                <ul>
                    @foreach ($summary['received'] as $r)
                        <li>{{ $r['quantity']->toPlainString() }} {{ $r['symbol'] }} received {{ Show::shortDay($r['date']) }} in {{ $r['account']->name }}@if ($r['what'] !== '') ({{ $r['what'] }})@endif, valued at {{ $r['value']->format() }} when received.</li>
                    @endforeach
                </ul>
                <p class="muted small">Not in Keep's income totals and not a sale. IRS rulings treat coins like these as income when received, at their value then; that value is their basis. <a href="{{ route('plan.investments.gains.received') }}">Received coins</a></p>
            @endif
        </section>

        <p class="no-print"><a href="{{ route('plan.investments.gains.how') }}">How Keep works out gains</a>, with every rule still to be confirmed.</p>
    </div>
    @include('partials.advice-foot')
@endsection

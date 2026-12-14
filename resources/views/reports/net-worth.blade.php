@extends('anvil-ui::layouts.app')

{{--
    Net worth over time (Keep 0.3, plan decisions W8 and W9; mockup report-net-worth,
    WM10): one line, a dot at each month end (a hollow one for today, when the month
    isn't over), the first and last values in the caption; then the table by Home's groups,
    with the change from the month end before. Archived accounts count up to the day they
    closed (W3).
    Keep 0.5 (plan step 12, mockup net-worth): with an investment account, the Investments
    group (each one's cash plus its holdings at the latest prices on or before the month end),
    a dashed second line for it, the finding sentence, and the "not advice" line at the foot.
--}}

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Net worth')
@section('eyebrow')<a href="{{ route('reports.spending', $range->query()) }}">Reports</a>@endsection
@section('heading', 'Net worth')

@section('content')
    @include('reports.frame', ['route' => 'reports.net-worth', 'name' => 'Net worth'])
    @php
        $rows = $report->rows;
        $first = reset($rows);
        $last = end($rows);
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="muted">What you own less what you owe, at the end of each month.</p>
        @if ($report->hasInvestments() && $first !== false && $last !== false)
            <p class="finding">Net worth was {{ $last['net']->format() }} on {{ Show::shortDay($last['day']) }}@if (count($rows) > 1), from {{ $first['net']->format() }} on {{ Show::shortDay($first['day']) }}@endif; the investment accounts were {{ $last['groups']['Investments']->format() }} of it.</p>
        @endif

        <section class="panel" aria-labelledby="nw-chart-title">
            <div class="panel-heading"><div><p class="eyebrow">Month ends</p><h2 id="nw-chart-title">Net worth over time</h2></div></div>
            <figure class="chart">
                <ul class="legend" aria-hidden="true"><li><span class="swatch line"></span>Net worth at the month end</li>@if ($report->hasInvestments())<li><span class="swatch dashed"></span>Investment accounts</li>@endif @if ($report->partial !== null)<li><span class="swatch hollow"></span>{{ Month::name($report->partial) }}: today, the {{ $today->format('jS') }}</li>@endif</ul>
                @component('reports.chart-plot', ['chart' => $chart])
                    @foreach ($chart['drawings'] as $size => $d)
                        <div class="chart-{{ $size }}">
                            <svg viewBox="0 0 {{ $d['w'] }} {{ $d['h'] }}" role="img" aria-labelledby="nw-{{ $size }}-t nw-{{ $size }}-d" focusable="false">
                                <title id="nw-{{ $size }}-t">{{ $chart['title'] }}</title>
                                <desc id="nw-{{ $size }}-d">{{ $chart['desc'] }}</desc>
                                @foreach ($d['grid'] as $y)
                                    <line class="grid" x1="0" x2="{{ $d['w'] }}" y1="{{ $y }}" y2="{{ $y }}" vector-effect="non-scaling-stroke"></line>
                                @endforeach
                                <line class="baseline" x1="0" x2="{{ $d['w'] }}" y1="{{ $d['zero'] }}" y2="{{ $d['zero'] }}" vector-effect="non-scaling-stroke"></line>
                                @if ($d['second'] !== null)
                                    <polyline class="line invest" points="{{ $d['second'] }}"></polyline>
                                @endif
                                <polyline class="line" points="{{ $d['points'] }}"></polyline>
                                @foreach ($d['dots'] as $dot)
                                    <circle class="{{ $dot['class'] }}" cx="{{ $dot['cx'] }}" cy="{{ $dot['cy'] }}" r="5"><title>{{ $dot['title'] }}</title></circle>
                                @endforeach
                            </svg>
                        </div>
                    @endforeach
                @endcomponent
                <figcaption>@if ($report->partial !== null)* {{ Month::name($report->partial) }} to today, the {{ $today->format('jS') }}. @endif Every account's balance at each month end, archived accounts included until the day they closed.@if ($report->hasInvestments()) Investment accounts at their cash plus their holdings, at the latest prices on or before each month end; a holding never priced at cost.@endif @if ($first !== false && $last !== false && count($rows) > 1) From {{ $first['net']->format() }} on {{ Show::shortDay($first['day']) }} to {{ $last['net']->format() }} on {{ Show::shortDay($last['day']) }}.@endif</figcaption>
            </figure>
        </section>

        <section class="panel" aria-labelledby="nw-table-title">
            <div class="panel-heading"><div><h2 id="nw-table-title">The table</h2><p class="muted small">Each group's total at the month end, and the change from the month end before.@if ($report->hasInvestments()) Investments: each investment account's cash plus its holdings; tax-advantaged accounts count fully, as Keep doesn't estimate tax. An account counts in the group of its kind today, in every month.@endif</p></div></div>
            <div class="table-wrap">
                <table class="report-table stack-table">
                    <caption class="visually-hidden">Net worth by group at each month end, {{ $range->label() }}</caption>
                    <thead><tr><th scope="col">Month end</th>@foreach ($report->groups() as $group)<th scope="col" class="numeric">{{ $group }}</th>@endforeach<th scope="col" class="numeric">Net worth</th><th scope="col" class="numeric">Change</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $month => $row)
                            <tr>
                                <th scope="row">{{ Show::shortDay($row['day']) }}@if ($month === $report->partial)*@endif</th>
                                @foreach ($row['groups'] as $group => $amount)<td class="numeric" data-label="{{ $group }}"><span class="amount">{{ $amount->format() }}</span></td>@endforeach
                                <td class="numeric" data-label="Net worth"><strong class="amount">{{ $row['net']->format() }}</strong></td>
                                <td class="numeric" data-label="Change"><span class="amount">{{ $row['change']->formatSigned() }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    @if ($report->hasInvestments())
        @include('partials.advice-foot')
    @endif
@endsection

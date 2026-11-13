@extends('anvil-ui::layouts.app')

{{--
    Money in and out by month (Keep 0.3, plan decisions W8 and W9; mockup report-in-out):
    two bars a month, money in solid and money out striped, then the table behind the
    chart. Transfers between your accounts are in neither.
--}}

@use('App\Support\Month')

@section('title', 'Money in and out')
@section('eyebrow')<a href="{{ route('reports.spending', $range->query()) }}">Reports</a>@endsection
@section('heading', 'Money in and out')

@section('content')
    @include('reports.frame', ['route' => 'reports.in-out', 'name' => 'Money in and out'])

    <div class="stack-lg">
        @include('partials.status')

        @if ($report->isEmpty())
            <section class="panel"><p>Nothing to show yet: no money came in or went out in {{ $range->label() }}. Transfers between your accounts aren't counted.</p></section>
        @else
            <p class="muted">Everything that came in and went out, transfers between your accounts left out. {{ $range->count() }}: {{ $report->in->format() }} in, {{ $report->out->format() }} out.</p>

            <section class="panel" aria-labelledby="io-chart-title">
                <div class="panel-heading"><div><p class="eyebrow">By month</p><h2 id="io-chart-title">Money in and out</h2></div></div>
                @include('reports.chart-in-out', ['chart' => $chart, 'id' => 'io-chart', 'partial' => $report->partial, 'caption' => 'Money in is solid, money out is striped; point at a bar for its figure.'])
            </section>
        @endif

        <section class="panel" aria-labelledby="io-table-title">
            <div class="panel-heading"><div><h2 id="io-table-title">The table</h2></div></div>
            <div class="table-wrap">
                <table class="report-table stack-table">
                    <caption class="visually-hidden">Money in, money out and the difference by month, {{ $range->label() }}</caption>
                    <thead><tr><th scope="col">Month</th><th scope="col" class="numeric">Money in</th><th scope="col" class="numeric">Money out</th><th scope="col" class="numeric">Difference</th></tr></thead>
                    <tbody>
                        @foreach ($report->rows as $month => $row)
                            <tr>
                                <th scope="row">{{ Month::label($month) }}@if ($month === $report->partial), to the {{ $today->format('jS') }}@endif</th>
                                <td class="numeric" data-label="Money in"><span class="amount">{{ $row['in']->format() }}</span></td>
                                <td class="numeric" data-label="Money out"><span class="amount">{{ $row['out']->format() }}</span></td>
                                <td class="numeric" data-label="Difference"><span class="amount">{{ $row['net']->formatSigned() }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr><th scope="row">{{ $range->count() }}</th><td class="numeric" data-label="Money in"><span class="amount">{{ $report->in->format() }}</span></td><td class="numeric" data-label="Money out"><span class="amount">{{ $report->out->format() }}</span></td><td class="numeric" data-label="Difference"><span class="amount">{{ $report->net->formatSigned() }}</span></td></tr>
                    </tfoot>
                </table>
            </div>
        </section>
    </div>
@endsection

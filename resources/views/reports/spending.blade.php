@extends('anvil-ui::layouts.app')

{{--
    Spending by category over time (Keep 0.3, plan decisions W8 and W9; mockup
    report-spending, WM11): the chart as small multiples, one row of bars per group on its
    own scale (a stacked chart would need a color per category); every category's figures
    in the table, months across and categories down, with what needs a category and each
    month's total, which is Spending's money out for the month.
--}}

@use('App\Support\Month')

@section('title', 'Spending by category')
@section('eyebrow')<a href="{{ route('reports.spending', $query) }}">Reports</a>@endsection
@section('heading', 'Spending by category')

@section('content')
    @include('reports.frame', ['route' => 'reports.spending', 'name' => 'Spending by category'])

    <div class="stack-lg">
        @include('partials.status')

        @if ($report->isEmpty())
            <section class="panel"><p>Nothing to show yet: no money went out in {{ $range->label() }}.</p></section>
        @else
            <p class="muted">Money out by category, {{ $range->label() }}: {{ $report->total->format() }}. Counted as Budget and Spending count it: a split line in its own category, a refund lowering its category, transfers left out.</p>

            <section class="panel" aria-labelledby="sp-chart-title">
                <div class="panel-heading"><div><p class="eyebrow">By group</p><h2 id="sp-chart-title">{{ $range->count() }} at a glance</h2></div></div>
                <figure class="chart">
                    <ul class="legend" aria-hidden="true"><li><span class="swatch in"></span>A month</li>@if ($report->partial !== null)<li><span class="swatch partial"></span>{{ Month::name($report->partial) }}, to the {{ $today->format('jS') }}</li>@endif</ul>
                    <ul class="multiples">
                        @foreach ($multiples as $i => $group)
                            <li>
                                <span class="m-name" aria-hidden="true">{{ $group['name'] }}</span>
                                <span class="m-chart">
                                    <svg viewBox="0 0 360 44" preserveAspectRatio="none" role="img" aria-labelledby="sp-m{{ $i }}-t sp-m{{ $i }}-d" focusable="false">
                                        <title id="sp-m{{ $i }}-t">{{ $group['name'] }} by month</title>
                                        <desc id="sp-m{{ $i }}-d">{{ collect($group['bars'])->pluck('title')->implode('; ') }}.</desc>
                                        <line class="baseline" x1="0" x2="360" y1="44" y2="44"></line>
                                        @foreach ($group['bars'] as $bar)
                                            <rect class="{{ $bar['class'] }}" x="{{ $bar['x'] }}" y="{{ $bar['y'] }}" width="{{ $bar['w'] }}" height="{{ $bar['h'] }}" rx="2"><title>{{ $bar['title'] }}</title></rect>
                                        @endforeach
                                    </svg>
                                </span>
                                <span class="m-total"><span class="amount">{{ $group['total']->format() }}</span><small>{{ strtolower($range->count()) }}</small></span>
                            </li>
                        @endforeach
                    </ul>
                    <figcaption>@if ($report->partial !== null)* {{ Month::name($report->partial) }} to the {{ $today->format('jS') }}, drawn lighter. @endif Each row has its own scale: its highest month is full height. The figures are in the table below.</figcaption>
                </figure>
            </section>
        @endif

        <section class="panel" aria-labelledby="sp-table-title">
            <div class="panel-heading"><div><h2 id="sp-table-title">The table</h2><p class="muted small">Months across, categories down, six months to a table.@if ($report->partial !== null) * {{ Month::name($report->partial) }} to the {{ $today->format('jS') }}.@endif</p></div></div>
            @php
                // Six months to a table, so each fits without scrolling sideways; the last one has the totals.
                $chunks = array_chunk($report->months, 6);
            @endphp
            <div class="stack">
                @foreach ($chunks as $c => $chunk)
                    @php
                        $last = $loop->last;
                        $label = fn (string $m): string => Month::label($m).($m === $report->partial ? ', to the '.$today->format('jS') : '');
                    @endphp
                    <div class="table-wrap">
                        <table class="report-table stack-table">
                            <caption class="visually-hidden">Spending by category, {{ Month::label($chunk[0]) }}{{ count($chunk) > 1 ? ' to '.Month::label(end($chunk)) : '' }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Category</th>
                                    @foreach ($chunk as $month)
                                        <th scope="col" class="numeric">{{ Month::first($month)->format('M').($month === $report->partial ? '*' : '') }}<span class="year">{{ substr($month, 0, 4) }}</span></th>
                                    @endforeach
                                    @if ($last)<th scope="col" class="numeric">Total</th>@endif
                                </tr>
                            </thead>
                            @foreach ($report->groups as $group)
                                <tbody>
                                    <tr class="group-row"><th scope="rowgroup" colspan="{{ count($chunk) + ($last ? 2 : 1) }}">{{ $group['name'] }}</th></tr>
                                    @foreach ($group['rows'] as $row)
                                        <tr>
                                            <th scope="row">{{ $row['category']->name }}@if ($row['category']->isRetired()) <span class="muted">(retired)</span>@endif</th>
                                            @foreach ($chunk as $month)
                                                @php $amount = $row['cells'][$month]; @endphp
                                                <td class="numeric" data-label="{{ $label($month) }}">@if ($amount->isZero())<span class="muted">—</span>@else<span class="amount">{{ $amount->format() }}</span>@endif</td>
                                            @endforeach
                                            @if ($last)<td class="numeric" data-label="Total"><span class="amount">{{ $row['total']->format() }}</span></td>@endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            @endforeach
                            @if (! $report->needsTotal->isZero())
                                <tbody>
                                    <tr>
                                        <th scope="row"><a href="{{ route('spending', ['category' => 'none', 'month' => 'all'] + $whoseQuery) }}">Needs a category</a></th>
                                        @foreach ($chunk as $month)
                                            @php $amount = $report->needs[$month]; @endphp
                                            <td class="numeric" data-label="{{ $label($month) }}">@if ($amount->isZero())<span class="muted">—</span>@else<span class="amount">{{ $amount->format() }}</span>@endif</td>
                                        @endforeach
                                        @if ($last)<td class="numeric" data-label="Total"><span class="amount">{{ $report->needsTotal->format() }}</span></td>@endif
                                    </tr>
                                </tbody>
                            @endif
                            <tfoot>
                                <tr>
                                    <th scope="row">Total</th>
                                    @foreach ($chunk as $month)
                                        <td class="numeric" data-label="{{ $label($month) }}"><span class="amount">{{ $report->totals[$month]->format() }}</span></td>
                                    @endforeach
                                    @if ($last)<td class="numeric" data-label="Total"><span class="amount">{{ $report->total->format() }}</span></td>@endif
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endforeach
            </div>
        </section>
    </div>
@endsection

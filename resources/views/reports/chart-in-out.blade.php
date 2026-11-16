{{--
    Money in and out by month as a bar chart drawn on the server (Keep 0.3, W9; WM9,
    WM10), on Home and in Reports: money in solid, money out striped, each bar with its
    figure as a title; the month that isn't over marked with an asterisk and drawn
    lighter. Two drawings of shapes only, one shown on a computer and one on a phone;
    the axis's amounts and the months are text beside and under them (reports.chart-plot).
      chart    App\Reports\Chart::inOut()
      id       a prefix for the drawings' ids
      partial  the month that isn't over, or null
      caption  the words after the footnote
--}}
@include('reports.chart-defs')
<figure class="chart">
    <ul class="legend" aria-hidden="true"><li><span class="swatch in"></span>Money in</li><li><span class="swatch out"></span>Money out</li></ul>
    @component('reports.chart-plot', ['chart' => $chart])
        @foreach ($chart['drawings'] as $size => $d)
            <div class="chart-{{ $size }}">
                <svg viewBox="0 0 {{ $d['w'] }} {{ $d['h'] }}" role="img" aria-labelledby="{{ $id }}-{{ $size }}-t {{ $id }}-{{ $size }}-d" focusable="false">
                    <title id="{{ $id }}-{{ $size }}-t">{{ $chart['title'] }}</title>
                    <desc id="{{ $id }}-{{ $size }}-d">{{ $chart['desc'] }}</desc>
                    @foreach ($d['grid'] as $y)
                        <line class="{{ $loop->last ? 'baseline' : 'grid' }}" x1="0" x2="{{ $d['w'] }}" y1="{{ $y }}" y2="{{ $y }}" vector-effect="non-scaling-stroke"></line>
                    @endforeach
                    @foreach ($d['bars'] as $bar)
                        <rect class="{{ $bar['class'] }}" x="{{ $bar['x'] }}" y="{{ $bar['y'] }}" width="{{ $bar['w'] }}" height="{{ $bar['h'] }}" rx="2"><title>{{ $bar['title'] }}</title></rect>
                    @endforeach
                </svg>
            </div>
        @endforeach
    @endcomponent
    <figcaption>@if ($partial !== null)* {{ App\Support\Month::name($partial) }} to the {{ Anvil\Core\Clock::now()->format('jS') }}. @endif{{ $caption }}</figcaption>
</figure>

{{--
    One of Plan's line charts (Keep 0.4, X17; App\Plan\PlanChart): the finding as a
    sentence above it, the legend (the dashed line named with its amount), the drawing
    with the same sentence as its title, and a link to the table with every value. The
    axis's amounts are text down the left (as 0.3's reports); under the drawing, the
    first and the last date (every month when there are a dozen or fewer, on a wide
    screen), so no label is squeezed into a day's slot.
      chart     App\Plan\PlanChart::line()
      id        a prefix for the ids
      legend    list of [swatch class, text]
      caption   the caption's first sentence
      table     the id of the table
--}}
@php
    $labels = array_values(array_filter($chart['months'], fn ($m) => $m['text'] !== ''));
    $ends = [$chart['ends'][0], $chart['ends'][1]];
    $every = count($chart['months']) <= 12 && count($labels) === count($chart['months']);
@endphp
<figure class="chart">
    <p class="finding" id="{{ $id }}-s">{{ $chart['title'] }}</p>
    <ul class="legend" aria-hidden="true">
        @foreach ($legend as [$swatch, $text])
            <li>@if ($swatch !== '')<span class="swatch {{ $swatch }}"></span>@endif{{ $text }}</li>
        @endforeach
    </ul>
    <div class="chart-plot">
        <ol class="chart-axis" aria-hidden="true">
            @foreach ($chart['axis'] as $label)
                <li><span>{{ $label }}</span></li>
            @endforeach
        </ol>
        <div class="chart-svg">
            @foreach ($chart['drawings'] as $size => $d)
                <div class="chart-{{ $size }}">
                    <svg viewBox="0 0 {{ $d['w'] }} {{ $d['h'] }}" role="img" aria-labelledby="{{ $id }}-{{ $size }}-t {{ $id }}-{{ $size }}-d" focusable="false">
                        <title id="{{ $id }}-{{ $size }}-t">{{ $chart['title'] }}</title>
                        <desc id="{{ $id }}-{{ $size }}-d">{{ $chart['desc'] }}</desc>
                        @foreach ($d['grid'] as $y)
                            <line class="grid" x1="0" x2="{{ $d['w'] }}" y1="{{ $y }}" y2="{{ $y }}" vector-effect="non-scaling-stroke"></line>
                        @endforeach
                        <line class="baseline" x1="0" x2="{{ $d['w'] }}" y1="{{ $d['zero'] }}" y2="{{ $d['zero'] }}" vector-effect="non-scaling-stroke"></line>
                        @if ($d['line'] !== null)
                            <line class="cushion" x1="0" x2="{{ $d['w'] }}" y1="{{ $d['line'] }}" y2="{{ $d['line'] }}" vector-effect="non-scaling-stroke"></line>
                        @endif
                        @if (($d['second'] ?? null) !== null)
                            <polyline class="line second" points="{{ $d['second'] }}"></polyline>
                        @endif
                        <polyline class="line" points="{{ $d['points'] }}"></polyline>
                        @foreach ($d['dots'] as $dot)
                            <circle class="dot" cx="{{ $dot['cx'] }}" cy="{{ $dot['cy'] }}" r="4"><title>{{ $dot['title'] }}</title></circle>
                        @endforeach
                        @if ($d['ring'] !== null)
                            <circle class="low-mark" cx="{{ $d['ring']['cx'] }}" cy="{{ $d['ring']['cy'] }}" r="6"><title>{{ $d['ring']['title'] }}</title></circle>
                        @endif
                    </svg>
                </div>
            @endforeach
        </div>
        @if ($every)
            <ol class="chart-months plan-every" aria-hidden="true">
                @foreach ($chart['months'] as $month)
                    <li>{{ $month['text'] }}</li>
                @endforeach
            </ol>
        @endif
        <ol @class(['chart-ends', 'plan-ends-narrow' => $every]) aria-hidden="true">
            <li>{{ $ends[0] }}</li>
            <li>{{ $ends[1] }}</li>
        </ol>
    </div>
    <figcaption>{{ $caption }} <a href="#{{ $table }}">The table, with every value</a>.</figcaption>
</figure>

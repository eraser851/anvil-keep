{{--
    A chart's frame (Keep 0.3, W9): the axis's amounts down the left, top step first,
    evenly spaced to match the drawing's grid lines; the drawing ($slot); and the months
    under it, one equal slot each (on a phone, with many months, every other one left
    blank). Text, not SVG, so it reads and is checked like any other text; the drawing's
    title and description say the same for a screen reader.
      chart  App\Reports\Chart::inOut() or ::netWorth()
--}}
<div class="chart-plot">
    <ol class="chart-axis" aria-hidden="true">
        @foreach ($chart['axis'] as $label)
            <li><span>{{ $label }}</span></li>
        @endforeach
    </ol>
    <div class="chart-svg">{{ $slot }}</div>
    <ol @class(['chart-months', 'many' => count($chart['months']) > 6]) aria-hidden="true">
        @foreach ($chart['months'] as $month)
            <li @class(['skip' => $month['skip']])>{{ $month['text'] }}</li>
        @endforeach
    </ol>
</div>

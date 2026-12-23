{{--
    The top of every report (Keep 0.3, W8; mockup questions WM8 and WM12): on paper, the
    report's name and range, under the shared layout's printed line (the household, Anvil
    Keep, and the day, on the household's clock); Spending's tabs, the three reports as
    tabs, and the date range as a plain GET form with the CSV file beside it. Printing is
    the browser's own Print: a button would need a script.
      range  App\Reports\ReportRange
      route  this report's route name
      name   this report's name
      query  the range and whose accounts are counted (Keep 0.7), for every link to a report
--}}
@use('App\Support\Month')
<p class="print-only report-print-title">{{ $name }}, {{ $range->label() }}{{ $whose->isEveryone() ? '' : ', '.$whose->label }}</p>
@include('partials.spending-tabs')
<nav class="subnav no-print" aria-label="Reports">
    <ul class="tabs">
        <li><a href="{{ route('reports.spending', $query) }}" @if ($route === 'reports.spending') aria-current="page" @endif>Spending by category</a></li>
        <li><a href="{{ route('reports.in-out', $query) }}" @if ($route === 'reports.in-out') aria-current="page" @endif>Money in and out</a></li>
        <li><a href="{{ route('reports.net-worth', $query) }}" @if ($route === 'reports.net-worth') aria-current="page" @endif>Net worth</a></li>
    </ul>
</nav>
@if ($whoseChoices !== [])
    <div class="stack-sm whose-above">
        @include('partials.whose', ['keep' => $range->query()])
    </div>
@endif
<section class="panel stack no-print" aria-label="Date range">
    <form class="range-form" method="get" action="{{ route($route) }}">
        @foreach ($whoseQuery as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        <div class="field">
            <label for="range-from">From</label>
            <select id="range-from" name="from">
                @foreach ($range->choices as $month)
                    <option value="{{ $month }}" @selected($month === $range->from)>{{ Month::label($month) }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="range-to">To</label>
            <select id="range-to" name="to">
                @foreach ($range->choices as $month)
                    <option value="{{ $month }}" @selected($month === $range->to)>{{ Month::label($month) }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="button secondary">Show</button>
        <a class="button secondary" href="{{ route($route, $query + ['format' => 'csv']) }}">Export as CSV</a>
    </form>
    <p class="chart-note">To print, use your browser's Print: the page prints as dark ink on white, with the table whole.</p>
</section>

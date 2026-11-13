{{--
    The top of every report (Keep 0.3, W8; mockup questions WM8 and WM12): the line a
    printed page starts with, Spending's tabs, the three reports as tabs, and the date
    range as a plain GET form with the CSV file beside it. Printing is the browser's own
    Print: a button would need a script.
      range  App\Reports\ReportRange
      route  this report's route name
      name   this report's name
--}}
@use('App\Support\Month')
@use('App\Support\Show')
@inject('settings', 'Anvil\Platform\SettingsStore')
<p class="print-only print-line">{{ config('anvil.name') }} · {{ $settings->business()['name'] ?? '' }} · {{ $name }}, {{ $range->label() }} · printed {{ Show::day(now()) }}</p>
@include('partials.spending-tabs')
<nav class="subnav no-print" aria-label="Reports">
    <ul class="tabs">
        <li><a href="{{ route('reports.spending', $range->query()) }}" @if ($route === 'reports.spending') aria-current="page" @endif>Spending by category</a></li>
        <li><a href="{{ route('reports.in-out', $range->query()) }}" @if ($route === 'reports.in-out') aria-current="page" @endif>Money in and out</a></li>
        <li><a href="{{ route('reports.net-worth', $range->query()) }}" @if ($route === 'reports.net-worth') aria-current="page" @endif>Net worth</a></li>
    </ul>
</nav>
<section class="panel stack no-print" aria-label="Date range">
    <form class="range-form" method="get" action="{{ route($route) }}">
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
        <a class="button secondary" href="{{ route($route, $range->query() + ['format' => 'csv']) }}">Export as CSV</a>
    </form>
    <p class="chart-note">To print, use your browser's Print: the page prints as dark ink on white, with the table whole.</p>
</section>

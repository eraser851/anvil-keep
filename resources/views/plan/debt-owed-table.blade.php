{{--
    The table behind the total-owed chart (Keep 0.4, X17): each month end, the plan chosen
    and minimums only; "Paid off" once a schedule has ended. The chart above shows the same,
    so the table starts closed. The chart's link goes to the heading (always on the page) and,
    with the page script, opens the table too (data-opens-for); with no script the next stop
    after the heading is the line that opens it. Open on paper (keep.css, print).
      schedule  the plan's App\Plan\Debt\Schedule
      minimums  minimums only, from the same debts
      label     the order's name
--}}
@use('App\Http\Controllers\DebtController')
@use('App\Support\Month')
@php
    $count = max(count($schedule->months), count($minimums->months));
    $first = Month::next(Month::of($schedule->starts));
    $cell = function ($s, int $i) {
        if (isset($s->months[$i])) return '<span class="amount">'.e($s->months[$i]->owedAfter->format()).'</span>';
        return $s->neverEnds ? '<span class="muted">Stopped</span>' : '<span class="muted">Paid off</span>';
    };
@endphp
<section class="panel" aria-labelledby="owed-table">
    <div class="panel-heading"><div><h2 id="owed-table">Total owed at each month end</h2></div></div>
    <details class="due-more" data-opens-for="owed-table">
    <summary>{{ $count === 1 ? 'Show the one month' : "Show all {$count} months" }}</summary>
    <div class="table-wrap">
        <table class="report-table owed-table">
            <caption class="visually-hidden">Total owed by month: {{ strtolower($label) }} and minimums only</caption>
            <thead><tr><th scope="col">Month</th><th scope="col" class="numeric">{{ $label }}</th><th scope="col" class="numeric">Minimums only</th></tr></thead>
            <tbody>
                @for ($i = 0; $i < $count; $i++)
                    <tr><th scope="row">{{ DebtController::short(Month::add($first, $i)) }}</th><td class="numeric">{!! $cell($schedule, $i) !!}</td><td class="numeric">{!! $cell($minimums, $i) !!}</td></tr>
                @endfor
            </tbody>
        </table>
    </div>
    </details>
</section>

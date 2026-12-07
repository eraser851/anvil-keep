{{--
    A schedule's warnings (Keep 0.4, plan section D; mockups XM28 and XM29): later months
    whose minimums are above the fixed monthly amount, paid anyway and marked; and a plan
    that is never paid off at this payment.
      schedule  App\Plan\Debt\Schedule
      label     the order's name
--}}
@use('App\Plan\Debt\Schedule')
@use('App\Http\Controllers\DebtController')
@use('App\Support\Month')
@use('App\Support\Show')
@php
    $marked = $schedule->markedMonths();
    $start = App\Money\Money::sum(array_map(fn ($d) => $d->owed, $schedule->debts));
    $lastMonth = $schedule->months[count($schedule->months) - 1] ?? null;
@endphp
@if ($marked !== [])
    <div class="notice warning" role="status">
        <strong>{{ Show::count(count($marked), 'month') }} {{ count($marked) === 1 ? 'pays' : 'pay' }} more than {{ $schedule->budget->format() }}.</strong>
        The minimums worked out from the debts' terms are above the fixed monthly amount: {{ $marked[0]->minimums->format() }} in {{ Month::label($marked[0]->month) }}{{ count($marked) > 1 ? ', the first of them' : '' }}. Those months pay the minimums anyway and are marked in the schedule. Month 1 can't be short: its amount is month 1's minimums plus your extra.
    </div>
@endif
@if ($schedule->neverEnds && $lastMonth !== null)
    <div class="notice danger" role="alert">
        <strong>At this payment, these debts are never paid off.</strong>
        @if ($schedule->stopReason === Schedule::STOPPED_NOT_FALLING)
            The total owed hasn't fallen for {{ Schedule::FLAT_MONTHS }} months running (to {{ Month::label($lastMonth->month) }}): {{ $start->format() }} at the start, {{ $lastMonth->owedAfter->format() }} then.
        @else
            The schedule hasn't ended after {{ Schedule::MAX_MONTHS }} months ({{ Month::label($lastMonth->month) }}): {{ $start->format() }} at the start, {{ $lastMonth->owedAfter->format() }} then.
        @endif
        The schedule up to that point is worked out.
    </div>
@endif

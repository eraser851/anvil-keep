@extends('anvil-ui::layouts.app')

{{--
    A plan's schedule, month by month (Keep 0.4, plan section D; mockups XM27 to XM29): the
    monthly amount, debt-free, interest and paid in all; when each debt is paid off; the
    marked months and "never paid off"; the total owed as a chart with its sentence and
    table; and the schedule itself, per month and debt: the balance carried in, interest,
    payment and the balance after, with the month's totals; its first twelve months, and the
    rest opened in place. For a plan being worked out
    (draft, with "Keep this plan") or a kept one (plan; read-only once set aside).
      schedule, minimums, order, names, chart   DebtController::scheduleView()
      draft     App\Plan\Debt\Draft, or null
      plan      App\Models\DebtPlan, or null
--}}

@use('App\Http\Controllers\DebtController')
@use('App\Plan\Debt\InterestMethod')
@use('App\Plan\Debt\Planner')
@use('App\Plan\Debt\TermsText')
@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Debt schedule')
@section('eyebrow', 'Plan')
@section('heading', 'Debt schedule')

@php
    $label = Planner::orderLabel($order);
    $first = $schedule->months[0] ?? null;
    $last = $schedule->months[count($schedule->months) - 1] ?? null;
    $marked = $schedule->markedMonths();
    $byKey = [];
    foreach ($schedule->debts as $d) $byKey[$d->key] = $d;
    $example = DebtController::example($schedule);
    // The first twelve months are shown; the rest open in place, as a table that carries on.
    $parts = array_values(array_filter([array_slice($schedule->months, 0, 12), array_slice($schedule->months, 12)]));
@endphp

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($plan !== null && ! $plan->isActive())
            <div class="notice info" role="status"><strong>Set aside on {{ Show::day($plan->updated_at === null ? null : Anvil\Core\Clock::local($plan->updated_at)) }}: kept, read-only.</strong> <a href="{{ route('plan.debt') }}">The plan you track now</a></div>
        @elseif ($plan !== null)
            <p class="lead">{{ $plan->name }}, the plan you track. <a href="{{ route('plan.debt') }}">Planned against actual</a></p>
        @else
            <p class="lead">Worked out, not kept yet. <x-change-link href="{{ route('plan.debt.new', $draft->query()) }}">Back to the three orders</x-change-link></p>
        @endif

        <dl class="figure-row">
            <div><dt>A month</dt><dd>{{ $schedule->budget->format() }}<small>Minimums {{ $first?->minimums->format() }} + {{ $schedule->extra->format() }} extra</small></dd></div>
            @if ($marked !== [])
                <div><dt>Marked months</dt><dd>{{ count($marked) }}<small>{{ DebtController::short($marked[0]->month) }} to {{ DebtController::short($marked[count($marked) - 1]->month) }}</small></dd></div>
            @endif
            <div><dt>Debt-free</dt><dd>@if ($schedule->neverEnds)Never<small>At this payment</small>@else{{ Month::label((string) $schedule->debtFreeMonth()) }}<small>{{ Show::count((int) $schedule->monthsToDebtFree(), 'month') }}</small>@endif</dd></div>
            <div><dt>Interest</dt><dd>{{ $schedule->totalInterest->format() }}<small>{{ $schedule->neverEnds ? 'Until the schedule stops' : 'Over the whole plan' }}</small></dd></div>
            <div><dt>Paid in all</dt><dd>{{ $schedule->totalPaid->format() }}<small>@if (! $schedule->neverEnds && $last !== null)The last month needs {{ $last->payment->format() }}@else Until the schedule stops @endif</small></dd></div>
        </dl>

        @include('plan.debt-warnings', ['schedule' => $schedule, 'label' => $label])

        @foreach ($schedule->debts as $d)
            @if ($d->terms->promoUntil !== null)
                <div class="notice info" role="status"><strong>{{ $d->name }}: {{ TermsText::promotion($d->terms) }}, then {{ TermsText::percent($d->terms->aprMilli) }}.</strong> If this promotion has deferred interest, ask your lender: Keep doesn't model interest charged back.</div>
            @endif
        @endforeach

        <section class="panel" aria-labelledby="ps-title">
            <div class="panel-heading"><div><p class="eyebrow">{{ $label }}, from {{ Show::day($schedule->starts) }}</p><h2 id="ps-title">When each debt is paid off</h2></div></div>
            <ul class="term-list">
                @foreach ($schedule->debts as $d)
                    <li>{{ $d->name }}: {{ isset($schedule->payoff[$d->key]) ? Month::label($schedule->payoff[$d->key]) : 'not paid off at this payment' }}@if ($d->terms->rateCanChange) <span class="muted">(its rate can change; the plan takes {{ TermsText::percent($d->terms->aprMilli) }} as constant)</span>@endif</li>
                @endforeach
            </ul>
            <p class="muted small">{{ DebtController::gap($schedule->starts) }}</p>
        </section>

        <section class="panel" aria-labelledby="dp-chart">
            <div class="panel-heading"><div><h2 id="dp-chart">Total owed, month by month</h2></div></div>
            @include('plan.chart', [
                'chart' => $chart,
                'id' => 'owed',
                'legend' => [['line', $label], ['dotted', 'Minimums only']],
                'caption' => 'The total owed on the '.Show::count(count($schedule->debts), 'debt').' at the start and at each month end.',
                'table' => 'owed-table',
            ])
        </section>

        @include('plan.debt-owed-table', ['schedule' => $schedule, 'minimums' => $minimums, 'label' => $label])

        <section class="panel" aria-labelledby="sched">
            <div class="panel-heading">
                <div>
                    <h2 id="sched">The schedule, month by month</h2>
                    <p class="muted small">Per month and debt: the balance carried in, the interest, the payment and the balance after.@if ($example !== null) {{ $example }}@endif</p>
                </div>
            </div>
            @foreach ($parts as $part)
            @if ($loop->index === 1)<details class="due-more"><summary>Show all {{ count($schedule->months) }} months</summary>@endif
            <div class="table-wrap">
                <table class="report-table sched-table">
                    <caption class="visually-hidden">{{ $label }} schedule: each month and debt{{ count($parts) === 1 ? '' : ', '.Month::label($part[0]->month).' to '.Month::label($part[count($part) - 1]->month) }}</caption>
                    <thead><tr><th scope="col">Debt</th><th scope="col" class="numeric">Carried in</th><th scope="col" class="numeric">Interest</th><th scope="col" class="numeric">Paid</th><th scope="col" class="numeric">After</th></tr></thead>
                    @foreach ($part as $m)
                        <tbody>
                            <tr><th scope="rowgroup" colspan="5">{{ Month::label($m->month) }}@if ($m->isMarked()), marked: the minimums, {{ $m->minimums->format() }}, are {{ $m->overBy->format() }} more than {{ $m->budget->format() }} and are paid anyway @endif</th></tr>
                            @foreach ($m->lines as $key => $line)
                                <tr @class(['paid-off' => $line->paidOff()])>
                                    <th scope="row">{{ $byKey[$key]->name ?? $names[$key] ?? '' }}@if ($line->paidOff()) (paid off)@endif @if ($line->promotional)(promotional rate)@endif</th>
                                    <td class="numeric" data-label="In"><span class="amount">{{ $line->carriedIn->format() }}</span></td>
                                    <td class="numeric" data-label="Interest"><span class="amount">{{ $line->interest->format() }}</span></td>
                                    <td class="numeric" data-label="Paid"><span class="amount">{{ $line->payment->format() }}</span></td>
                                    <td class="numeric" data-label="After"><span class="amount">{{ $line->after->format() }}</span></td>
                                </tr>
                            @endforeach
                            <tr class="month-total">
                                <th scope="row">{{ DebtController::short($m->month) }} in all</th>
                                <td class="numeric" data-label=""></td>
                                <td class="numeric" data-label="Interest"><span class="amount">{{ $m->interest->format() }}</span></td>
                                <td class="numeric" data-label="Paid"><span class="amount">{{ $m->payment->format() }}</span></td>
                                <td class="numeric" data-label="Owed after"><span class="amount">{{ $m->owedAfter->format() }}</span></td>
                            </tr>
                        </tbody>
                    @endforeach
                </table>
            </div>
            @if ($loop->index === 1)</details>@endif
            @endforeach
        </section>

        @if ($draft !== null && $draft->canKeep())
            @can('change-household')
            <form method="post" action="{{ route('plan.debt.store') }}" class="panel stack-sm">
                @csrf
                @foreach ($draft->query() as $k => $v)
                    @foreach ((array) $v as $one)
                        <input type="hidden" name="{{ is_array($v) ? $k.'[]' : $k }}" value="{{ $one }}">
                    @endforeach
                @endforeach
                <p>Keep this plan ({{ $label }}, from {{ Show::shortDay($draft->startsOn) }}, {{ $schedule->budget->format() }} a month) and track it against your payments from {{ Month::label(Month::next(Month::of($draft->startsOn))) }}.</p>
                <div class="form-actions"><button type="submit" class="button primary">Keep this plan</button></div>
            </form>
            @endcan
        @endif

        @include('plan.debt-how')
    </div>
@endsection

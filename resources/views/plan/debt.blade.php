@extends('anvil-ui::layouts.app')

{{--
    Plan › Debt with a plan kept (Keep 0.4, plan decision X13; mockups XM30 to XM32): the
    plan in a line, its figures, and planned against actual for each month that has ended
    since month 1: by balance (the measure) and paid against planned, with the planned and
    actual balances and payments and a card's new spending. A missed payment and a loan
    whose interest isn't recorded are said in words, with "Update to the statement's
    balance". "Start again from today" works out a new plan; this one is kept, listed.
      plan      App\Models\DebtPlan, the active one
      schedule  its App\Plan\Debt\Schedule
      tracked   App\Plan\Debt\Tracking::of()
      missing   the debts owed today with no terms
--}}

@use('App\Http\Controllers\DebtController')
@use('App\Plan\Debt\Planner')
@use('App\Plan\Debt\StatementBalance')
@use('App\Plan\Debt\TermsText')
@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Debt')
@section('eyebrow', 'Plan')
@section('heading', 'Debt')

@php
    $label = Planner::orderLabel($plan->order());
    $names = array_map(fn ($d) => $d->name, $schedule->debts);
    $terms = [];
    foreach ($schedule->debts as $d) $terms[$d->key] = $d->terms;
    $months = $tracked['months'];
    $latest = $months === [] ? null : $months[count($months) - 1];
    $signed = fn ($m) => $m->isZero() ? 'As planned' : $m->formatSigned();
    $notes = [];
    foreach ($months as $m) {
        foreach ($m['rows'] as $row) {
            $when = $row->account->name.' in '.Month::name($row->month);
            if ($row->paidAgainstPlanned()->isPositive() && $row->behindBy()->isPositive() && $row->newSpending->isPositive()) {
                $notes[] = $when.' says both: it paid '.$row->paidAgainstPlanned()->formatSigned().' against the plan ('.$row->actualPayment->format().' against '.$row->plannedPayment->format().') and is behind by balance, because of '.$row->newSpending->format().' of new spending.';
            }
            foreach ($row->interestRows as $t) {
                $notes[] = $t->payee === StatementBalance::PAYEE
                    ? $when.': the statement\'s balance was brought in on '.Show::monthDay($t->date).' (one transaction of '.$t->amount()->formatSigned().', Interest and fees), so the actual balance is the lender\'s.'
                    : $when.': '.$t->amount()->formatSigned().' in Interest and fees on '.Show::monthDay($t->date).'.';
            }
            if ($row->credits !== [] && $m !== $latest) {
                $notes[] = $when.': '.Show::count(count($row->credits), 'credit').' of '.$row->creditsTotal()->format().' ('.implode(', ', array_map(fn ($t) => Show::monthDay($t->date), $row->credits)).') '.(count($row->credits) === 1 ? 'isn\'t' : 'aren\'t').' counted as a payment.';
            }
        }
    }
@endphp

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($missing !== [])
            <div class="notice info" role="status"><strong>{{ Show::list(array_map(fn ($c) => $c['account']->name, $missing)) }} {{ count($missing) === 1 ? 'has' : 'have' }} no terms yet,</strong> so {{ count($missing) === 1 ? 'it isn\'t' : 'they aren\'t' }} in a plan. <span class="cluster">@foreach ($missing as $c)<x-change-link href="{{ route('plan.debt.terms', $c['account']) }}">Add {{ $c['account']->name }}'s terms</x-change-link> @endforeach</span></div>
        @endif

        <p class="lead">The plan started {{ Show::day($plan->starts_on) }}: {{ strtolower($label) }}, {{ Show::list($names) }}, {{ $plan->budget()->format() }} a month. As of {{ Show::day($today) }}.</p>
        <p class="muted small">Tracking begins with the first full month after the plan's start: the plan started {{ Show::shortDay($plan->starts_on) }}, so {{ Month::name($tracked['first']) }} is its first month. Anything between a start date and the first full month is not tracked.</p>

        <dl class="figure-row">
            <div><dt>A month</dt><dd>{{ $plan->budget()->format() }}<small>Minimums {{ ($schedule->months[0] ?? null)?->minimums->format() }} + {{ $plan->extra()->format() }} extra</small></dd></div>
            <div><dt>Debt-free, as planned</dt><dd>@if ($schedule->neverEnds)Never<small>At this payment</small>@else{{ Month::label((string) $schedule->debtFreeMonth()) }}<small>{{ Show::count((int) $schedule->monthsToDebtFree(), 'month') }}</small>@endif</dd></div>
            <div><dt>Interest, as planned</dt><dd>{{ $schedule->totalInterest->format() }}<small>Over the whole plan</small></dd></div>
            <div><dt>The schedule</dt><dd class="figure-link"><a href="{{ route('plan.debt.show', $plan) }}">Month by month</a></dd></div>
        </dl>

        @if ($latest === null)
            <div class="notice info" role="status"><strong>The first month ends {{ Show::shortDay(Month::last($tracked['first'])) }}.</strong> Planned against actual shows here once it has ended.</div>
        @else
            @foreach ($latest['rows'] as $row)
                @if ($row->actualPayment->isZero() && $row->plannedPayment->isPositive())
                    <div class="notice warning" role="status">
                        <strong>{{ $row->account->name }}: no payment in {{ Month::name($row->month) }}. @if ($row->behindBy()->isPositive())Behind by {{ $row->behindBy()->format() }}.@elseif ($row->aheadBy()->isPositive())Ahead by {{ $row->aheadBy()->format() }}.@endif</strong>
                        Paid against planned: {{ $row->paidAgainstPlanned()->formatSigned() }} (the plan had {{ $row->plannedPayment->format() }}, its minimum {{ $row->plannedMinimum->format() }}@if (($due = ($terms[$row->account->id] ?? null)?->dueDay) !== null), due {{ Show::monthDay(Month::first($row->month)->setDay(min($due, Month::last($row->month)->day))) }}@endif).
                        @if ($row->isCard() && $row->newSpending->isPositive()) New spending in {{ Month::name($row->month) }}: {{ $row->newSpending->format() }}.@endif
                        @if ($row->credits !== []) {{ Show::count(count($row->credits), 'credit') }} of {{ $row->creditsTotal()->format() }} ({{ implode(', ', array_map(fn ($t) => Show::monthDay($t->date), $row->credits)) }}) {{ count($row->credits) === 1 ? 'isn\'t' : 'aren\'t' }} counted as a payment.@endif
                    </div>
                @elseif ($row->credits !== [])
                    <p class="muted small">{{ $row->account->name }} in {{ Month::name($row->month) }}: {{ Show::count(count($row->credits), 'credit') }} of {{ $row->creditsTotal()->format() }} ({{ implode(', ', array_map(fn ($t) => Show::monthDay($t->date), $row->credits)) }}) {{ count($row->credits) === 1 ? 'isn\'t' : 'aren\'t' }} counted as a payment.</p>
                @endif
                @if ($row->interestNotRecorded() && $row->aheadBy()->isPositive())
                    <div class="notice info" role="status">
                        <strong>{{ $row->account->name }}: ahead by {{ $row->aheadBy()->format() }}, but no interest is recorded on it.</strong>
                        Its balance falls by the whole payment, so it looks ahead of the plan by about a month's interest. <x-change-link href="{{ route('accounts.statement', $row->account) }}">Update to the statement's balance</x-change-link>
                    </div>
                @endif
            @endforeach

            <section class="panel" aria-labelledby="tk-title">
                <div class="panel-heading"><div><h2 id="tk-title">Planned against actual</h2><p class="muted small">A payment is a transfer into the debt account dated in the month. The actual balance is the account's balance at the month's end.</p></div></div>
                <div class="table-wrap">
                    <table class="report-table track-table stack-table">
                        <caption class="visually-hidden">Planned against actual, by month and debt</caption>
                        <thead><tr><th scope="col">Debt</th><th scope="col">By balance</th><th scope="col" class="numeric">Paid against planned</th><th scope="col" class="numeric">Balance, planned</th><th scope="col" class="numeric">Balance, actual</th><th scope="col" class="numeric">Paid, planned</th><th scope="col" class="numeric">Paid, actual</th><th scope="col" class="numeric">New card spending</th></tr></thead>
                        @foreach ($months as $m)
                            <tbody>
                                <tr><th scope="rowgroup" colspan="8">{{ Month::label($m['month']) }}</th></tr>
                                @foreach ($m['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row->account->name }}</th>
                                        <td data-label="By balance">@if ($row->behindBy()->isPositive())<span class="behind">Behind by {{ $row->behindBy()->format() }}</span>@elseif ($row->aheadBy()->isPositive())<span class="ahead">Ahead by {{ $row->aheadBy()->format() }}</span>@else As planned @endif</td>
                                        <td class="numeric" data-label="Paid against planned">{{ $signed($row->paidAgainstPlanned()) }}</td>
                                        <td class="numeric" data-label="Balance, planned"><span class="amount">{{ $row->plannedBalance->format() }}</span></td>
                                        <td class="numeric" data-label="Balance, actual"><span class="amount">{{ $row->actualBalance->format() }}</span></td>
                                        <td class="numeric" data-label="Paid, planned"><span class="amount">{{ $row->plannedPayment->format() }}</span></td>
                                        <td class="numeric" data-label="Paid, actual"><span class="amount">{{ $row->actualPayment->format() }}</span></td>
                                        <td class="numeric" data-label="New card spending">@if ($row->isCard())<span class="amount">{{ $row->newSpending->format() }}</span>@else<span class="muted">—</span>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
                <p class="muted small">"By balance" compares what is owed at the month's end; "paid against planned" compares the payments.</p>
                @foreach ($notes as $note)
                    <p class="muted small">{{ $note }}</p>
                @endforeach
            </section>
        @endif

        @can('change-household')
        <form method="get" action="{{ route('plan.debt.new') }}" class="panel stack">
            <input type="hidden" name="from" value="{{ $plan->id }}">
            <p>Start again from today: a new plan from today's balances. This one is kept, read-only, and listed.</p>
            <div class="form-actions"><button type="submit" class="button secondary">Start again from today</button></div>
        </form>
        @endcan

        <details class="how panel">
            <summary>How Keep tracks the plan</summary>
            <ol>
                <li>Tracking begins with month 1, the first full month after the start date, and shows each month once it has ended.</li>
                <li>A month's payment into a debt is the transfers into that account dated in that month. Refunds and credits that aren't transfers are not payments; a credit with no category is listed apart.</li>
                <li>The actual balance is the account's balance at the month's end, from the same figures as everywhere else in Keep. The balance is the measure: ahead when less is owed than planned, behind when more.</li>
                <li>Paid against planned is the month's payments less the plan's payment for that debt.</li>
                <li>New card spending is money out on the card that isn't a transfer or Interest and fees; the plan takes new charges as zero, so it explains a card's balance not falling.</li>
                <li>A loan whose bank files carry the payments but not the interest looks ahead of the plan. "Update to the statement's balance" on its page adds one transaction for the difference, in Interest and fees, only when you ask.</li>
            </ol>
        </details>

        @include('plan.debt-earlier')
    </div>
@endsection

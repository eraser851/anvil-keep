@extends('anvil-ui::layouts.app')

{{--
    Plan › Goals (Keep 0.4, plan sections A, B and G; mockups XM3 to XM9 and XM11): the
    emergency-fund gauge at the top, then each goal with what it holds, its target and
    percentage, what it needs a month by its date (or that the date has passed), its pace
    over the last 3 complete months and where its money is; an account holding less than
    its earmarks is said so. Arithmetic only: nothing here says what to save.
--}}

@use('App\Plan\Gauge\GaugeFigures')
@use('App\Support\Meter')
@use('App\Support\Show')

@section('title', 'Goals')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')
@section('actions')
    <x-change-link class="button primary" href="{{ route('goals.create') }}">Add a goal</x-change-link>
@endsection

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @foreach ($earmarks as $e)
            @if ($e['short']->isPositive())
                <div class="notice warning" role="status">
                    <strong>{{ $e['account']->name }} holds {{ $e['short']->format() }} less than its earmarks.</strong>
                    It holds {{ $e['balance']->format() }}; its earmarks add up to {{ $e['earmarks']->format() }}: {{ Show::list(array_map(fn ($p) => $p['goal']->name.' '.$p['amount']->format(), $e['per'])) }}. Keep doesn't move or cut any earmark.
                </div>
            @endif
        @endforeach

        @if ($items === [] && $archived->isEmpty())
            <x-empty-state illustration="budget" title="Save toward something">
                A goal is a target amount, and a date if you like. Its money can be a whole account, money set aside inside an account, or what you record by hand.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('goals.create') }}">Add a goal</x-change-link>
                </x-slot:actions>
            </x-empty-state>
            <p class="muted small">The emergency-fund gauge shows here once one goal is marked as the emergency fund.</p>
        @else
            @if ($gauge->state === GaugeFigures::NO_GOAL)
                <p class="muted small">The emergency-fund gauge shows here once one goal is marked as the emergency fund.</p>
            @elseif ($gauge->state === GaugeFigures::FIRST_USE)
                <section class="panel stack" aria-labelledby="gauge-title">
                    <div class="panel-heading"><div><p class="eyebrow">Emergency fund</p><h2 id="gauge-title">{{ Gate::allows('change-household') ? 'Mark your essential categories' : 'No essential categories yet' }}</h2></div></div>
                    <p>The gauge counts money out in the categories you mark as essential, plus your recurring payments into loans.@can('change-household') A suggested set is offered; nothing is marked until you save it.@endcan</p>
                    <div class="cluster"><x-change-link class="button primary" href="{{ route('gauge.essential') }}">Mark your essential categories</x-change-link></div>
                </section>
            @else
                <section class="panel stack" aria-labelledby="gauge-title">
                    <div class="panel-heading"><div><p class="eyebrow">Emergency fund</p><h2 id="gauge-title">How many months of essentials it covers</h2></div><a href="{{ route('gauge') }}">How this is worked out</a></div>
                    @include('plan.gauge-summary', ['gauge' => $gauge])
                    @if ($gauge->state === GaugeFigures::READY && $gauge->source === 'history')
                        <p class="muted small">Essential spending averaged over the last {{ $gauge->historyMonths }} complete months ({{ App\Support\Month::label($gauge->rows[0]['month']) }} to {{ App\Support\Month::label($gauge->rows[count($gauge->rows) - 1]['month']) }}): {{ $gauge->monthly->format() }} a month.</p>
                    @endif
                </section>
            @endif

            <section class="panel" aria-labelledby="goals-title">
                <div class="panel-heading"><div><p class="eyebrow">Goals</p><h2 id="goals-title">Your goals</h2></div><x-change-link class="button secondary" href="{{ route('goals.create') }}">Add a goal</x-change-link></div>
                @php $listed = array_values(array_filter($items, fn ($i) => ! $i['goal']->is_emergency || $gauge->state === GaugeFigures::NO_GOAL)); @endphp
                @if ($listed === [])
                    <p class="muted">@if ($items === []) No goal in use. @else Only the emergency fund so far. <a href="{{ route('goals.show', $items[0]['goal']) }}">See it</a>.@endif</p>
                @else
                    <ul class="goal-list">
                        @foreach ($listed as $item)
                            @php
                                $goal = $item['goal'];
                                $f = $item['figures'];
                                $short = collect($earmarks)->first(fn ($e) => $goal->isEarmark() && $e['account']->id === $goal->account_id && $e['short']->isPositive());
                            @endphp
                            <li>
                                <div class="goal-top">
                                    <a href="{{ route('goals.show', $goal) }}">{{ $goal->name }}</a>
                                    <span>
                                        @if ($goal->status === App\Models\Goal::REACHED)<span class="tag">Reached</span> @endif
                                        <span class="amount">{{ $f->saved->format() }}</span>@if ($f->target !== null) of <span class="amount">{{ $f->target->format() }}</span> · {{ $f->percent }}%@endif
                                    </span>
                                </div>
                                <div class="goal-bottom">
                                    @if ($f->target !== null)
                                        <svg class="meter" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="meter-track" width="100" height="6"></rect><rect class="meter-fill" width="{{ Meter::width($f->saved, $f->target) }}" height="6"></rect></svg>
                                    @endif
                                    <span>
                                        @if ($f->reachedOffered && $goal->status !== App\Models\Goal::REACHED)
                                            The target is reached. <a href="{{ route('goals.show', $goal) }}">Mark it as reached</a> when you're ready.
                                        @elseif ($f->datePassed)
                                            The date has passed. {{ $f->left->format() }} is still to save.
                                        @elseif ($f->needed !== null)
                                            {{ $f->needed->format() }} a month to reach it by {{ Show::shortDay($goal->target_date) }} ({{ Show::count($f->monthsLeft, 'month') }})
                                        @else
                                            No target date.
                                        @endif
                                    </span>
                                </div>
                                <div class="goal-bottom">
                                    <span class="goal-where">{{ $goal->isByHand() ? 'Recorded by hand: Keep can\'t check it against a balance' : $goal->moneyLabel() }}@if ($short !== null) · <span class="below-line">holds less than its earmarks</span>@endif @if ($goal->account?->isArchived()) · <span class="below-line">{{ $goal->account->name }} is archived</span>@endif</span>
                                    @unless ($goal->is_emergency)
                                        <span>@if ($f->noProgress()) No progress in the last 3 months. @else Last 3 months: {{ $f->pace->formatSigned() }} a month.@if ($f->aboutMonths !== null) At this pace, about {{ Show::count($f->aboutMonths, 'month') }}.@endif @endif</span>
                                    @endunless
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @foreach ($earmarks as $e)
                @unless ($e['short']->isPositive())
                    <p class="muted small">{{ $e['account']->name }} holds {{ $e['balance']->format() }}; {{ $e['earmarks']->format() }} of it is earmarked ({{ Show::list(array_map(fn ($p) => $p['goal']->name, $e['per'])) }}) and {{ $e['free']->format() }} is not.</p>
                @endunless
            @endforeach

            @if ($archived->isNotEmpty())
                <p class="muted small">Archived: {{ Show::list($archived->map(fn ($g) => $g->name)->all()) }}. <a href="{{ route('goals.show', $archived->first()) }}">See {{ $archived->count() === 1 ? 'it' : 'the first' }}</a></p>
            @endif
        @endif
    </div>
@endsection

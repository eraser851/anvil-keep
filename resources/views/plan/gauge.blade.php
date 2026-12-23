@extends('anvil-ui::layouts.app')

{{--
    Plan › Goals › Emergency fund (Keep 0.4, plan section B, X4; mockups XM11 to XM14):
    the months covered, the two figures behind it, the months behind the monthly figure
    as a table (each essential category and the loan payments), how it is worked out, and
    the target and source. A typed figure is "typed by you" wherever it shows. No default
    target and no advice: only the arithmetic.
--}}

@use('App\Plan\Gauge\GaugeFigures')
@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Emergency fund')
@section('heading', 'Emergency fund')

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($gauge->state === GaugeFigures::NO_GOAL)
            <section class="panel stack">
                <p><strong>No goal is the emergency fund yet.</strong> {{ Gate::allows('change-household') ? 'Mark one as the emergency fund, or add one: its' : 'Its' }} money can be a whole account, earmarks or recorded by hand.</p>
                <div class="cluster"><x-change-link class="button primary" href="{{ route('goals.create') }}">Add a goal</x-change-link> <a href="{{ route('plan') }}">See your goals</a></div>
            </section>
        @elseif ($gauge->state === GaugeFigures::FIRST_USE)
            <section class="panel stack">
                <p><strong>{{ Gate::allows('change-household') ? 'Mark your essential categories first.' : 'No category is marked as essential yet.' }}</strong> The gauge counts money out in them, plus your recurring payments into loans.</p>
                <div class="cluster"><x-change-link class="button primary" href="{{ route('gauge.essential') }}">Mark your essential categories</x-change-link></div>
            </section>
        @else
            <section class="panel stack" aria-labelledby="g-title">
                <div class="panel-heading"><div><p class="eyebrow">Emergency money: {{ strtolower(substr($gauge->goal->moneyLabel(), 0, 1)).substr($gauge->goal->moneyLabel(), 1) }}</p><h2 id="g-title">Months of essentials covered</h2></div><a href="{{ route('goals.show', $gauge->goal) }}">{{ $gauge->goal->name }}</a></div>
                @include('plan.gauge-summary', ['gauge' => $gauge])
                @if ($gauge->state === GaugeFigures::READY)
                    @if ($gauge->source === 'typed')
                        <p class="muted small">The monthly figure is {{ $gauge->typed->format() }}, <span class="typed-mark">typed by you</span>@if ($gauge->typedOn !== null) on {{ Show::monthDay($gauge->typedOn) }}@endif.@if ($gauge->historyMonthly !== null) From your history it would be {{ $gauge->historyMonthly->format() }}.@endif</p>
                    @elseif ($gauge->source === 'budget')
                        <p class="muted small">The monthly figure is this month's budget in the essential categories, plus the loans' payment items due this month: {{ $gauge->monthly->format() }}.@if ($gauge->historyMonthly !== null) From your history it would be {{ $gauge->historyMonthly->format() }}.@endif</p>
                    @else
                        <p class="muted small">The monthly figure is the average of the last {{ $gauge->historyMonths }} complete months, {{ Month::label($gauge->rows[0]['month']) }} to {{ Month::label($gauge->rows[count($gauge->rows) - 1]['month']) }}; the current month never counts.</p>
                    @endif
                    <dl class="figure-row">
                        <div><dt>Emergency money</dt><dd>{{ $gauge->money->format() }}<small>{{ $gauge->goal->isWhole() ? $gauge->goal->account->name."'s balance today" : 'What the goal holds today' }}</small></dd></div>
                        <div><dt>Essential spending</dt><dd>{{ $gauge->monthly->format() }}<small>A month, {{ $gauge->source === 'typed' ? 'typed by you' : ($gauge->source === 'budget' ? 'from this month\'s budget' : 'from '.$gauge->historyMonths.' months') }}</small></dd></div>
                        @if ($gauge->targetAmount !== null)
                            <div><dt>To the target</dt><dd>{{ $gauge->toTarget()->format() }}<small>@if ($gauge->targetMonths !== null){{ $gauge->targetMonths }} × {{ $gauge->monthly->format() }} = {{ $gauge->targetAmount->format() }}@else The goal's target, {{ $gauge->targetAmount->format() }}@endif</small></dd></div>
                        @endif
                    </dl>
                @endif
            </section>

            @if ($gauge->rows !== [])
                <section class="panel" aria-labelledby="g-table">
                    <div class="panel-heading"><div><h2 id="g-table">The {{ $gauge->historyMonths === 6 ? 'six' : $gauge->historyMonths }} months behind the figure</h2><p class="muted small">Counted as Spending counts it: split lines in their own category, refunds lowering their category, transfers left out; plus the recurring transfers into loans.</p></div></div>
                    <div class="table-wrap">
                        <table class="report-table stack-table">
                            <caption class="visually-hidden">Essential spending by category and month</caption>
                            <thead><tr><th scope="col">Category</th>@foreach ($gauge->rows as $row)<th scope="col" class="numeric">{{ Month::first($row['month'])->format('M Y') }}</th>@endforeach</tr></thead>
                            <tbody>
                                @foreach ($categories as $category)
                                    <tr>
                                        <th scope="row">{{ $category->name }}</th>
                                        @foreach ($gauge->rows as $row)
                                            @php $amount = $row['categories'][$category->id] ?? null; @endphp
                                            <td class="numeric" data-label="{{ Month::first($row['month'])->format('M Y') }}">@if ($amount === null || $amount->isZero())<span class="muted">—</span>@else<span class="amount">{{ $amount->format() }}</span>@endif</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                @php $loanNames = collect($gauge->rows)->flatMap(fn ($r) => array_column($r['loan_rows'], 'item'))->unique()->values(); @endphp
                                @foreach ($loanNames as $name)
                                    <tr>
                                        <th scope="row">{{ $name }} (transfer)</th>
                                        @foreach ($gauge->rows as $row)
                                            @php $paid = App\Money\Money::sum(array_column(array_filter($row['loan_rows'], fn ($r) => $r['item'] === $name), 'amount')); @endphp
                                            <td class="numeric" data-label="{{ Month::first($row['month'])->format('M Y') }}">@if ($paid->isZero())<span class="muted">—</span>@else<span class="amount">{{ $paid->format() }}</span>@endif</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                <tr class="row-low"><th scope="row">Essential</th>@foreach ($gauge->rows as $row)<td class="numeric" data-label="{{ Month::first($row['month'])->format('M Y') }}"><span class="amount">{{ $row['essential']->format() }}</span></td>@endforeach</tr>
                            </tbody>
                        </table>
                    </div>
                    @if ($gauge->historyMonthly !== null)
                        <p class="how">{{ $gauge->historyMonths === 6 ? 'Six' : ucfirst((string) $gauge->historyMonths) }} months {{ $gauge->sum->format() }} ÷ {{ $gauge->historyMonths }} = {{ $gauge->historyMonthly->format() }} a month, half up.@if ($gauge->state === GaugeFigures::READY && $gauge->source === 'history') Months covered = {{ $gauge->money->format() }} ÷ {{ $gauge->monthly->format() }}, rounded down to one decimal: {{ $gauge->months() }}.@endif</p>
                    @endif
                </section>
            @endif

            @can('change-household')
            <section class="panel" aria-labelledby="g-set">
                <div class="panel-heading"><div><p class="eyebrow">Emergency fund</p><h2 id="g-set">Target and source</h2></div></div>
                @php
                    $months = $gauge->goal->target_months;
                    $choice = old('target', $months === 3 ? '3' : ($months === 6 ? '6' : ($months === null ? 'none' : 'other')));
                @endphp
                <form method="post" action="{{ route('gauge.save') }}" class="stack" novalidate>
                    @csrf
                    <fieldset class="inline-choices">
                        <legend>Target, in months of essentials</legend>
                        <label class="choice"><input type="radio" name="target" value="none" @checked($choice === 'none')><span>No target</span></label>
                        <label class="choice"><input type="radio" name="target" value="3" @checked($choice === '3')><span>3</span></label>
                        <label class="choice"><input type="radio" name="target" value="6" @checked($choice === '6')><span>6</span></label>
                        <label class="choice"><input type="radio" name="target" value="other" @checked($choice === 'other')><span>Another number</span></label>
                    </fieldset>
                    <div class="form-grid">
                        <x-anvil-ui::field name="months" label="Months" inputmode="numeric" :value="old('months', $months !== null && ! in_array($months, [3, 6], true) ? (string) $months : '')" help="Yours to set; there is no default. Without one, the gauge shows months covered only." />
                        <div class="field">
                            <label for="t-source">The monthly figure comes from</label>
                            <select id="t-source" name="source">
                                <option value="history" @selected($gauge->source === 'history')>The last 6 complete months</option>
                                <option value="budget" @selected($gauge->source === 'budget')>This month's budget</option>
                                <option value="typed" @selected($gauge->source === 'typed')>A figure I type</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="t-typed">Essential spending a month, typed <span class="muted">(for "A figure I type")</span></label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="t-typed" name="typed" type="text" inputmode="decimal" value="{{ old('typed', $gauge->typed?->toPlainString()) }}" placeholder="For example 3,000.00" autocomplete="off" aria-describedby="t-typed-help{{ $errors->has('typed') ? ' t-typed-error' : '' }}" @error('typed') aria-invalid="true" @enderror></div>
                            <p class="help" id="t-typed-help">Shown as "typed by you" wherever it appears.</p>
                            @error('typed')<p class="error" id="t-typed-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div class="form-actions"><button type="submit" class="button secondary">Save</button><x-change-link href="{{ route('gauge.essential') }}">Change the essential categories</x-change-link></div>
                </form>
            </section>
            @endcan
        @endif
    </div>
@endsection

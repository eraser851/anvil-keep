@extends('anvil-ui::layouts.app')

{{--
    Setting a month up (Keep 0.2, plan decisions V1 to V3; mockup question VM2): start
    from last month's amounts (what a month you don't set already has), the
    three-month average, or blank; each category's amount with last month's and the
    average beside it; rollover per category; the household's budget type; the money
    you expect.
--}}

@use('App\Support\Month')

@section('title', 'Set up '.Month::name($month))
@section('heading', 'Set up '.Month::name($month).'\'s budget')

@section('eyebrow')
    <x-crumbs :trail="['Budget' => route('budget'), Month::label($month) => null]" />
@endsection

@section('content')
    @php
        $three = [Month::name(Month::add($month, -3)), Month::name(Month::add($month, -2)), Month::name(Month::previous($month))];
        $short = substr($three[0], 0, 3).' to '.substr($three[2], 0, 3);
    @endphp
    <div class="stack-lg">
        @include('partials.status')

        <div class="grid-2">
            <section class="panel stack" aria-labelledby="start-title">
                <h2 id="start-title">Start from</h2>
                <form class="stack-sm" method="get" action="{{ route('budget.setup') }}" novalidate>
                    <input type="hidden" name="month" value="{{ $month }}">
                    <fieldset class="stack-sm">
                        <legend class="visually-hidden">Start from</legend>
                        <label class="choice"><input type="radio" name="start" value="copy" @checked($start === 'copy')><span>{{ Month::name($previous) }}'s amounts, as they are <span class="help">A month you don't set copies the month before, so this is what {{ Month::name($month) }} has now.</span></span></label>
                        <label class="choice"><input type="radio" name="start" value="average" @checked($start === 'average')><span>The average of what you spent in {{ $three[0] }}, {{ $three[1] }} and {{ $three[2] }} <span class="help">Rounded to the cent. Categories with no spending start at $0.00.</span></span></label>
                        <label class="choice"><input type="radio" name="start" value="blank" @checked($start === 'blank')><span>Nothing: type every amount</span></label>
                    </fieldset>
                    <div class="form-actions"><button type="submit" class="button secondary">Show these amounts</button></div>
                </form>
            </section>

            <section class="panel stack" aria-labelledby="type-title">
                <h2 id="type-title">How the household budgets</h2>
                <fieldset class="stack-sm">
                    <legend class="visually-hidden">Budget type</legend>
                    <label class="choice"><input type="radio" name="mode" value="classic" form="setup-form" @checked(old('mode', $mode) === 'classic')><span>An amount per category each month <span class="help">Rollover only where you turn it on.</span></span></label>
                    <label class="choice"><input type="radio" name="mode" value="envelope" form="setup-form" @checked(old('mode', $mode) === 'envelope')><span>Envelopes <span class="help">Assign the month's money in; every category rolls over; moves are kept in the history.</span></span></label>
                </fieldset>
                <p class="muted small">A household setting: it changes every month's view, not only {{ Month::name($month) }}'s.</p>
            </section>
        </div>

        <form id="setup-form" class="stack-lg" method="post" action="{{ route('budget.setup.store') }}" novalidate>
            @csrf
            <input type="hidden" name="month" value="{{ $month }}">

            <section class="panel" aria-labelledby="amounts-title">
                <div class="panel-heading"><div><p class="eyebrow">{{ Month::label($month) }}</p><h2 id="amounts-title">Amounts</h2><p class="muted small">A category left at $0.00 has no budget: its spending shows under Not budgeted. Rollover carries what is left, or overspent, into the next month.</p></div></div>
                <div class="table-wrap">
                    <table class="budget-table setup-table stack-table">
                        <caption class="visually-hidden">{{ Month::name($month) }}'s amount for each category, beside {{ Month::name($previous) }}'s and the three-month average</caption>
                        <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">{{ Month::name($previous) }}</th><th scope="col" class="numeric">Average, {{ $short }}</th><th scope="col">{{ Month::name($month) }}</th><th scope="col">Rollover</th></tr></thead>
                        @foreach ($out->groupBy(fn ($c) => $c->group->name) as $group => $categories)
                            <tbody>
                                <tr class="group-row"><th scope="rowgroup" colspan="5">{{ $group }}</th></tr>
                                @foreach ($categories as $category)
                                    @php $id = 'n-'.$category->id; @endphp
                                    <tr>
                                        <th scope="row" data-label="Category"><label for="{{ $id }}">{{ $category->name }}</label></th>
                                        <td class="numeric" data-label="{{ Month::name($previous) }}">@isset($before[$category->id])<span class="amount">{{ $before[$category->id]->format() }}</span>@else<span class="muted">—</span>@endisset</td>
                                        <td class="numeric" data-label="Average, {{ $short }}"><span class="amount">{{ ($average[$category->id] ?? App\Money\Money::zero())->format() }}</span></td>
                                        <td data-label="{{ Month::name($month) }}">
                                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="{{ $id }}" name="amount[{{ $category->id }}]" type="text" inputmode="decimal" value="{{ $values[$category->id] }}" placeholder="0.00" autocomplete="off" @error('amount.'.$category->id) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror></div>
                                            @error('amount.'.$category->id)<p class="error" id="{{ $id }}-error">{{ $message }}</p>@enderror
                                        </td>
                                        <td data-label="Rolls over"><label class="choice"><input type="checkbox" name="rollover[]" value="{{ $category->id }}" @checked(isset($rollover[$category->id]))><span class="visually-hidden">{{ $category->name }} </span><span>Rolls over</span></label></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                        <tfoot><tr><td>Total</td><td class="numeric" data-label="{{ Month::name($previous) }}"><span class="amount">{{ $totals['before']->format() }}</span></td><td class="numeric" data-label="Average"><span class="amount">{{ $totals['average']->format() }}</span></td><td data-label="{{ Month::name($month) }}"><span class="amount">{{ $totals['now']->format() }}</span></td><td></td></tr></tfoot>
                    </table>
                </div>
            </section>

            @if ($in->isNotEmpty())
                <section class="panel stack" aria-labelledby="expect-title">
                    <h2 id="expect-title">Money you expect</h2>
                    @foreach ($in as $category)
                        <div class="field narrow-field">
                            <label for="exp-{{ $category->id }}">{{ $category->name }}, {{ Month::name($month) }}</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="exp-{{ $category->id }}" name="amount[{{ $category->id }}]" type="text" inputmode="decimal" value="{{ old('amount.'.$category->id, isset($expected[$category->id]) ? $expected[$category->id]->toPlainString() : '') }}" placeholder="0.00" autocomplete="off" aria-describedby="exp-{{ $category->id }}-help"></div>
                            <p class="help" id="exp-{{ $category->id }}-help">Optional.@if ($category->name === 'Paycheck' && $paydays !== null) {{ $paydays }}@endif</p>
                        </div>
                    @endforeach
                </section>
            @endif

            <div class="form-actions">
                <button type="submit" class="button primary">Save {{ Month::name($month) }}'s budget</button>
                <a class="button secondary" href="{{ route('budget') }}">Cancel</a>
            </div>
        </form>
    </div>
@endsection

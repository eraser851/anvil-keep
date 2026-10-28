@extends('anvil-ui::layouts.app')

{{--
    The bill calendar (Keep 0.2, plan decision V10; mockup questions VM5 and VM10):
    the month as a grid and as a list (below 900 px the list replaces the grid),
    each item on its day, paid ones linked to what paid them, the next 30 days.
--}}

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Bills')
@section('eyebrow', 'Budget')
@section('heading', 'Budget')

@section('actions')
    <a class="button secondary" href="{{ route('recurring.index') }}">Review what Keep found ({{ $proposals }})</a>
    <a class="button primary" href="{{ route('bills.create') }}">Add a bill</a>
@endsection

@section('content')
    @include('partials.budget-tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($items->isEmpty())
            <x-empty-state illustration="bills" title="No bills yet">
                Keep looks through your history for bills, subscriptions and paychecks that repeat, and shows them here by day. Import a few months of statements, or add one by hand.
                <x-slot:actions>
                    <a class="button primary" href="{{ route('bills.create') }}">Add a bill</a>
                    @if ($proposals > 0)
                        <a href="{{ route('recurring.index') }}">See what repeats ({{ $proposals }})</a>
                    @else
                        <a href="{{ route('imports.create') }}">Import a statement</a>
                    @endif
                </x-slot:actions>
            </x-empty-state>
        @else
            @php
                $billCount = count(array_filter($coming['items'], fn ($c) => ! $c['item']->isTransfer() && $c['item']->amount_minor < 0));
                $transferNames = array_values(array_unique(array_map(fn ($c) => $c['item']->name, array_filter($coming['items'], fn ($c) => $c['item']->isTransfer()))));
                sort($transferNames);
                $paydays = array_map(fn ($c) => Show::monthDay($c['date']), array_values(array_filter($coming['items'], fn ($c) => $c['item']->amount_minor > 0)));
            @endphp
            <nav class="month-nav" aria-label="Months">
                <a href="{{ route('bills.index', ['month' => Month::previous($month), 'view' => $view === 'list' ? 'list' : null]) }}">‹ {{ Month::name(Month::previous($month)) }}</a>
                <strong>{{ Month::label($month) }}</strong>
                <a href="{{ route('bills.index', ['month' => Month::next($month), 'view' => $view === 'list' ? 'list' : null]) }}">{{ Month::name(Month::next($month)) }} ›</a>
            </nav>

            <section class="stat-strip" aria-label="The next 30 days">
                <div><p>Next 30 days</p><strong class="amount">{{ $coming['out']->format() }}</strong><small>{{ Show::count($billCount, 'bill or subscription', 'bills and subscriptions') }}</small></div>
                <div><p>Transfers</p><strong class="amount">{{ $coming['transfers']->format() }}</strong><small>{{ $transferNames === [] ? 'None due' : Show::list($transferNames) }}</small></div>
                <div><p>Money in</p><strong class="amount">{{ $coming['in']->format() }}</strong><small>{{ $paydays === [] ? 'None expected' : 'Expected '.Show::list($paydays) }}</small></div>
                <div><p>Not seen yet</p><strong>{{ count($notSeen) }}</strong><small>@if ($notSeen === []) Everything due was seen @else {{ Show::list(array_map(fn ($c) => $c['item']->name.', due '.Show::monthDay($c['date']), $notSeen)) }} @endif</small></div>
            </section>

            <section class="panel" aria-labelledby="cal-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">{{ Month::label($month) }}</p>
                        <h2 id="cal-title">{{ $view === 'grid' ? 'Month' : 'List' }}</h2>
                        <p class="muted small">Paid ones are linked to their transaction. Transfers (a loan payment, a card's autopay) are shown, never counted as spending.</p>
                    </div>
                    <nav class="cluster" aria-label="View">
                        <a href="{{ route('bills.index', ['month' => $month]) }}" @if ($view === 'grid') aria-current="page" @endif>Month grid</a>
                        <a href="{{ route('bills.index', ['month' => $month, 'view' => 'list']) }}" @if ($view === 'list') aria-current="page" @endif>List</a>
                    </nav>
                </div>

                @if ($view === 'grid')
                    <div class="on-wide">
                        <div class="table-wrap">
                            <table class="calendar">
                                <caption class="visually-hidden">{{ Month::label($month) }}: bills, subscriptions and paychecks by day</caption>
                                <thead><tr>@foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $day)<th scope="col">{{ $day }}</th>@endforeach</tr></thead>
                                <tbody>
                                    @foreach ($weeks as $week)
                                        <tr>
                                            @foreach ($week as $day)
                                                @php $isToday = $day->format('Y-m-d') === $today->format('Y-m-d'); @endphp
                                                <td @class(['outside' => Month::of($day) !== $month, 'today' => $isToday]) @if ($isToday) aria-current="date" @endif>
                                                    <span class="day">{{ $day->day }}</span>
                                                    @if (Month::of($day) === $month && isset($byDay[$day->format('Y-m-d')]))
                                                        <ul>
                                                            @foreach ($byDay[$day->format('Y-m-d')] as $entry)
                                                                <li>{{ $entry['item']->name }} <span class="amount">@include('bills.expected', ['item' => $entry['item']])</span>@include('bills.state', ['entry' => $entry])</li>
                                                            @endforeach
                                                        </ul>
                                                    @endif
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="on-narrow">
                        @include('bills.list', ['entries' => $calendar, 'caption' => Month::label($month).': bills, subscriptions and paychecks, by date', 'idPrefix' => 'narrow'])
                    </div>
                @else
                    @include('bills.list', ['entries' => $calendar, 'caption' => Month::label($month).': bills, subscriptions and paychecks, by date', 'idPrefix' => 'list'])
                @endif
            </section>

            <section class="panel" aria-labelledby="next-title">
                <div class="panel-heading"><div><p class="eyebrow">Coming up</p><h2 id="next-title">The next 30 days</h2><p class="muted small">From {{ Show::monthDay($coming['from']) }} to {{ Show::monthDay($coming['to']) }}.</p></div></div>
                @include('bills.list', ['entries' => array_map(fn ($c) => $c + ['status' => 'due', 'paid' => null], $coming['items']), 'caption' => 'From '.Show::monthDay($coming['from']).' to '.Show::monthDay($coming['to']).': what is expected', 'idPrefix' => 'next'])
            </section>

            <section class="panel" aria-labelledby="items-title">
                <div class="panel-heading"><div><p class="eyebrow">Every one</p><h2 id="items-title">Bills, subscriptions and income</h2></div><a href="{{ route('subscriptions') }}">Subscriptions</a></div>
                <ul class="due-list">
                    @foreach ($items as $item)
                        <li><span><a href="{{ route('bills.edit', $item) }}">{{ $item->name }}</a> <span class="meta">{{ $item->kindLabel() }} · {{ $item->rhythm->label() }}@if ($item->next_date !== null) · next {{ Show::monthDay($item->next_date) }}@endif</span></span><span class="amount">@include('bills.expected', ['item' => $item])</span></li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
@endsection

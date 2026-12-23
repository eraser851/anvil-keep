@extends('anvil-ui::layouts.app')

{{--
    The bill calendar (Keep 0.2, plan decision V10; mockup questions VM5 and VM10):
    the month as a grid and as a list (up to 1050 px the list replaces the grid),
    each item on its day, paid ones linked to what paid them, the next 30 days.
--}}

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Bills')
@section('eyebrow', 'Budget')
@section('heading', 'Budget')

@section('actions')
    <a class="button secondary" href="{{ route('recurring.index') }}">{{ Gate::allows('change-household') ? 'Review what Keep found' : 'What Keep found' }} ({{ $proposals }})</a>
    <x-change-link class="button primary" href="{{ route('bills.create') }}">Add a bill</x-change-link>
@endsection

@section('content')
    @include('partials.budget-tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($items->isEmpty())
            <x-empty-state illustration="bills" title="No bills yet" viewer="Bills, subscriptions and paychecks that repeat show here by day once someone who can change the household confirms them.">
                Keep looks through your history for bills, subscriptions and paychecks that repeat, and shows them here by day. Import a few months of statements, or add one by hand.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('bills.create') }}">Add a bill</x-change-link>
                    @if ($proposals > 0)
                        <a href="{{ route('recurring.index') }}">See what repeats ({{ $proposals }})</a>
                    @else
                        <x-change-link href="{{ route('imports.create') }}">Import a statement</x-change-link>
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
                <div><p>Next 30 days</p><strong class="amount">{{ $coming['out']->format() }}</strong><small class="stat-note">{{ Show::count($billCount, 'bill or subscription', 'bills and subscriptions') }}</small></div>
                <div><p>Transfers</p><strong class="amount">{{ $coming['transfers']->format() }}</strong><small class="stat-note">{{ $transferNames === [] ? 'None due' : Show::list($transferNames) }}</small></div>
                <div><p>Money in</p><strong class="amount">{{ $coming['in']->format() }}</strong><small class="stat-note">{{ $paydays === [] ? 'None expected' : 'Expected '.Show::list($paydays) }}</small></div>
                <div><p>Not seen yet</p><strong>{{ count($notSeen) }}</strong><small class="stat-note">@if ($notSeen === []) Everything due was seen @else {{ Show::list(array_map(fn ($c) => $c['item']->name.', due '.Show::monthDay($c['date']), $notSeen)) }} @endif</small></div>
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
                        @php
                            $next = $item->next_date;
                            $nextText = $next?->format('Y-m-d');
                            $isSkipped = $nextText !== null && isset($skipped[$item->id][$nextText]);
                            $ended = $next === null || ($item->ends_on !== null && $nextText > $item->ends_on->format('Y-m-d'));
                            $then = $nextExpected[$item->id] ?? null;
                        @endphp
                        <li @class(['skipped' => $isSkipped])>
                            <span>
                                <x-change-link :text="true" href="{{ route('bills.edit', $item) }}">{{ $item->name }}</x-change-link>
                                <span class="meta">{{ $item->kindLabel() }} · {{ $item->rhythm->label() }}@if ($ended) · no date left @elseif ($isSkipped) · next <span class="was">{{ Show::monthDay($next) }}</span> skipped{{ '' }}@if ($then !== null), then {{ Show::monthDay($then) }}@endif @else · next {{ Show::monthDay($next) }}@if ($nextText < $today->format('Y-m-d')) · not seen yet @endif @endif</span>
                                @if ($item->ends_on !== null)<span class="ends">Ends on {{ Show::shortDay($item->ends_on) }}</span>@endif
                            </span>
                            <span class="due-actions">
                                <span class="amount">@include('bills.expected', ['item' => $item])</span>
                                @if ($isSkipped)
                                    @can('change-household')
                                    <form class="skip-form" method="post" action="{{ route('bills.unskip', $item) }}">@csrf<input type="hidden" name="date" value="{{ $nextText }}"><button type="submit" class="button secondary">Undo<span class="visually-hidden"> the skip of {{ $item->name }}, {{ Show::monthDay($next) }}</span></button></form>
                                    @endcan
                                @elseif (! $ended)
                                    @can('change-household')
                                    <form class="skip-form" method="post" action="{{ route('bills.skip', $item) }}">@csrf<input type="hidden" name="date" value="{{ $nextText }}"><button type="submit" class="button secondary">Skip this one<span class="visually-hidden">: {{ $item->name }}, {{ Show::monthDay($next) }}</span></button></form>
                                    @endcan
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="panel" aria-labelledby="once-title">
            <div class="panel-heading"><div><p class="eyebrow">Expected once</p><h2 id="once-title">One-time items</h2><p class="muted small">Counted in cash flow on its date until you link the transaction that paid it.</p></div><x-change-link class="button secondary" href="{{ route('planned.create') }}">Add a one-time item</x-change-link></div>
            @if ($once->isEmpty())
                <p class="muted">None. A one-time item is a bill or a payment expected once, such as a car registration fee.</p>
            @else
                <div class="table-wrap">
                    <table class="bill-table stack-table">
                        <caption class="visually-hidden">One-time expected items</caption>
                        <thead><tr><th scope="col">Name</th><th scope="col">Date</th><th scope="col">Account</th><th scope="col" class="numeric">Amount</th><th scope="col">Done</th></tr></thead>
                        <tbody>
                            @foreach ($once as $o)
                                <tr>
                                    <th scope="row"><x-change-link :text="true" href="{{ route('planned.edit', $o) }}">{{ $o->name }}</x-change-link>@if ($o->category !== null)<span class="ends">{{ $o->category->label() }}</span>@elseif ($o->transferAccount !== null)<span class="ends">Transfer to {{ $o->transferAccount->name }}</span>@endif</th>
                                    <td data-label="Date"><time datetime="{{ Show::iso($o->date) }}">{{ Show::shortDay($o->date) }}</time></td>
                                    <td data-label="Account">{{ $o->account->name }}</td>
                                    <td class="numeric" data-label="Amount"><span class="amount">{{ $o->amount()->formatSigned() }}</span></td>
                                    <td data-label="Done">@if ($o->isDone())<a href="{{ route('transactions.edit', $o->transaction_id) }}">Paid {{ Show::monthDay($o->transaction?->date) }}</a>@can('change-household') · <a href="{{ route('planned.link', $o) }}">Change<span class="visually-hidden"> the payment of {{ $o->name }}</span></a>@endcan @else<x-change-link href="{{ route('planned.link', $o) }}">Link the payment<span class="visually-hidden"> of {{ $o->name }}</span></x-change-link>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
@endsection

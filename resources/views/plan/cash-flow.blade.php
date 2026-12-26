@extends('anvil-ui::layouts.app')

{{--
    Plan › Cash flow (Keep 0.4, plan section C, X5 to X8; mockups XM16 to XM21): which
    account (or all, added up), 30, 60 or 90 days, everyday spending on or off; the
    warning, a card with no payment item, an overdue bill assumed tomorrow; the chart
    with its sentence, the low point, and the days with something on them (every day on
    request; on a phone, a list of the days; the overdue ones assumed tomorrow are one row that
    opens in place, as the notice above lists them); the account's cushion and warning; how it
    is worked out. Arithmetic only: nothing here says what to do.
--}}

@use('App\Http\Controllers\CashFlowController')
@use('App\Models\Account')
@use('App\Accounts\AccountKind')
@use('App\Plan\CashFlow\Event')
@use('App\Support\Show')

@section('title', 'Cash flow')
@section('eyebrow', 'Plan')
@section('heading', 'Cash flow')

@php
    $warnings = $projection->warnings();
    $overdue = collect($projection->accounts)->flatMap(fn ($p) => $p->overdue())->unique(fn ($e) => $e->item?->id.'|'.$e->since)->values();
    $listed = collect($projection->accounts)->flatMap(fn ($p) => $p->overdueListed)->values();
    $rows = $one === null ? null : ($every ? $one->days : $one->eventDays());
    // Two or more overdue ones assumed on a day are one row that opens in place; the day's other events follow it.
    $assumed = fn (array $day): array => array_values(array_filter($day['events'], fn ($e) => $e->kind === Event::OVERDUE));
    $others = fn (array $day): array => array_values(array_filter($day['events'], fn ($e) => $e->kind !== Event::OVERDUE));
@endphp

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        <section class="panel stack" aria-label="What to show">
            <form class="controls" method="get" action="{{ route('cash-flow') }}">
                <input type="hidden" name="shown" value="1">
                <div class="field">
                    <label for="cf-account">Show</label>
                    <select id="cf-account" name="account">
                        <option value="all" @selected($one === null)>All included, added up</option>
                        @foreach ($projection->accounts as $p)
                            <option value="{{ $p->account->id }}" @selected($one?->account->id === $p->account->id)>{{ $p->account->name }}</option>
                        @endforeach
                    </select>
                </div>
                <fieldset class="inline-choices">
                    <legend>Days ahead</legend>
                    @foreach (App\Plan\CashFlow\CashFlow::HORIZONS as $h)
                        <label class="choice"><input type="radio" name="days" value="{{ $h }}" @checked($projection->horizon === $h)><span>{{ $h }}</span></label>
                    @endforeach
                </fieldset>
                <label class="choice"><input type="checkbox" name="everyday" value="1" @checked($projection->everyday)><span>Everyday spending</span></label>
                <button type="submit" class="button secondary">Show</button>
            </form>
        </section>

        @foreach ($warnings as $w)
            @php $cause = $w->warning['cause']; @endphp
            <div class="notice warning" role="status">
                <strong>{{ $w->account->name }}: {{ Show::monthDay($w->warning['date']) }}, {{ $w->warning['balance']->format() }}, {{ $w->cushion->isZero() ? 'below zero' : 'below your cushion of '.$w->cushion->format() }}.</strong>
                @if ($cause === null)
                    From everyday spending (no bill that day)@if ($w->everyday !== null): {{ $w->everyday->perDay()->abs()->format() }} a day from the last {{ $w->everyday->days }} days{{ '' }}@endif.
                @else
                    From {{ $cause }} that day.
                @endif
                @if ($w->account->kind === AccountKind::Cash)
                    ATM top-ups are transfers and aren't projected. The warning is switched on for this account; a cash account is left out of it otherwise.
                @endif
                @if ($one?->account->id !== $w->account->id)<a href="{{ route('cash-flow', ['account' => $w->account->id] + $query) }}">See {{ $w->account->name }}</a>@endif
            </div>
        @endforeach

        @if ($cards !== [])
            <div class="notice info" role="status">
                <strong>{{ Show::list(array_map(fn ($c) => $c['account']->name, $cards)) }} {{ count($cards) === 1 ? 'has' : 'have' }} no payment item,</strong>
                so {{ count($cards) === 1 ? 'its' : 'their' }} {{ Show::list(array_map(fn ($c) => $c['balance']->abs()->format(), $cards)) }} {{ count($cards) === 1 ? 'isn\'t' : 'aren\'t' }} in this projection.
                <div class="cluster">
                    @foreach ($cards as $c)
                        <x-change-link class="button secondary" href="{{ route('bills.create', ['kind' => 'transfer', 'transfer' => $c['account']->id, 'name' => $c['account']->name.' payment']) }}">Add its payment @if (count($cards) > 1)({{ $c['account']->name }})@else<span class="visually-hidden">: {{ $c['account']->name }}</span>@endif</x-change-link>
                    @endforeach
                </div>
            </div>
        @endif

        @if ($overdue->count() === 1)
            @php $e = $overdue[0]; @endphp
            <div class="notice info" role="status">
                <strong>{{ $e->item->name }}: {{ strtolower(substr($e->note(), 0, 1)).substr($e->note(), 1) }}.</strong>
                {{ $e->amount->formatSigned() }} on {{ Show::monthDay($e->date) }}.
                <div class="cluster">
                    <x-change-link class="button secondary" href="{{ route('cash-flow.overdue', ['item' => $e->item->id, 'date' => $e->since]) }}">It was paid<span class="visually-hidden">: {{ $e->item->name }}</span></x-change-link>
                    <x-change-link class="button secondary" href="{{ route('cash-flow.overdue', ['item' => $e->item->id, 'date' => $e->since]) }}">Skip this one<span class="visually-hidden">: {{ $e->item->name }}</span></x-change-link>
                </div>
            </div>
        @elseif ($overdue->count() > 1)
            <div class="notice info" role="status">
                <strong>{{ $overdue->count() }} expected dates haven't been seen, so each is assumed tomorrow, {{ Show::monthDay($overdue[0]->date) }}.</strong>
                @can('change-household')For each: it was paid, or skip this one.@endcan
                <ul class="due-list">
                    @foreach ($overdue as $i => $e)
                        @if ($i === 3 && $overdue->count() > 4)
                            </ul><details class="due-more"><summary>{{ $overdue->count() - 3 }} more</summary><ul class="due-list">
                        @endif
                        <li><span>{{ $e->item->name }} <span class="meta">{{ $e->since === $today ? 'due today' : 'since '.Show::monthDay($e->since) }}, {{ $e->amount->formatSigned() }}</span></span><x-change-link class="button secondary" href="{{ route('cash-flow.overdue', ['item' => $e->item->id, 'date' => $e->since]) }}">What happened<span class="visually-hidden"> to {{ $e->item->name }}, {{ Show::monthDay($e->since) }}</span></x-change-link></li>
                    @endforeach
                </ul>
                @if ($overdue->count() > 4)</details>@endif
            </div>
        @endif

        @if ($listed->isNotEmpty())
            <p class="muted small">Overdue by more than {{ App\Plan\CashFlow\CashFlow::OVERDUE_DAYS }} days, listed and not counted: {{ Show::list($listed->map(fn ($l) => $l['item']->name.', expected '.Show::shortDay($l['since']))->all()) }}.</p>
        @endif

        @if ($projection->horizon > 30)
            <div class="notice info" role="status"><strong>Further out is less certain:</strong> only what you've confirmed is counted.</div>
        @endif

        <section class="panel" aria-labelledby="cf-chart-title">
            <div class="panel-heading"><div><p class="eyebrow">Next {{ $projection->horizon }} days, to {{ Show::shortDay($projection->to) }}</p><h2 id="cf-chart-title">{{ $one === null ? CashFlowController::names($projection).', added up' : $one->account->name }}</h2></div></div>
            @if ($one !== null)
                <dl class="figure-row">
                    <div><dt>Today</dt><dd>{{ $one->start->format() }}<small>End of {{ Show::monthDay($today) }}</small></dd></div>
                    <div><dt>Lowest</dt><dd>{{ $one->low['balance']->format() }}<small>{{ Show::day($one->low['date']) }}</small></dd></div>
                    <div><dt>In {{ $projection->horizon }} days</dt><dd>{{ $one->end()->format() }}<small>{{ Show::day($projection->to) }}</small></dd></div>
                    <div><dt>Cushion</dt><dd>{{ $one->cushion->format() }}<small>@if (! $one->warns)Warning off @elseif ($one->warning !== null)Crossed on {{ Show::monthDay($one->warning['date']) }} @else Not crossed @endif</small></dd></div>
                </dl>
            @else
                <dl class="figure-row">
                    <div><dt>Lowest, added up</dt><dd>{{ $projection->allLow['balance']->format() }}<small>{{ Show::day($projection->allLow['date']) }}</small></dd></div>
                    @foreach ($projection->accounts as $p)
                        <div><dt>{{ $p->account->name }} lowest</dt><dd>{{ $p->low['balance']->format() }}<small>{{ Show::day($p->low['date']) }}</small></dd></div>
                    @endforeach
                </dl>
            @endif
            @include('plan.chart', [
                'chart' => $chart,
                'id' => 'cf',
                'legend' => [['line', 'End-of-day balance'], ['dashed', $one === null ? 'Zero' : 'Your cushion, '.$one->cushion->format()], ['ring', 'Ring: the lowest day']],
                'caption' => 'Bills, income and transfers on their expected dates, one-time items'.($projection->everyday ? ', and everyday spending spread evenly.' : '; everyday spending is switched off.'),
                'table' => 'cf-table',
            ])
        </section>

        @if ($one !== null)
            <section class="panel" aria-labelledby="cf-table">
                <div class="panel-heading">
                    <div>
                        <h2 id="cf-table">{{ $every ? 'Every day' : 'The days with something on them' }}</h2>
                        <p class="muted small">
                            @unless ($every) Each day with a bill, income, transfer or one-time item, and the lowest day.@endunless
                            @if ($one->everyday !== null)
                                Everyday spending is {{ $one->everyday->total->format() }} over {{ $one->everyday->days }} days, spread evenly: {{ $one->everyday->perDay()->abs()->format() }} a day, give or take a cent.@if ($one->everyday->isShort()) {{ $one->account->name }} has {{ $one->everyday->days }} days of history, so those are used.@endif
                            @else
                                Everyday spending is switched off.
                            @endif
                            @if ($every)<a href="{{ route('cash-flow', $query) }}">Show only the days with something on them</a>@else<a href="{{ route('cash-flow', $query + ['every' => 1]) }}">Show every day</a>@endif
                        </p>
                    </div>
                </div>
                <div class="event-table">
                    <div class="table-wrap">
                        <table class="report-table">
                            <caption class="visually-hidden">{{ $one->account->name }}: what happens each day and the balance at its end</caption>
                            <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col" class="numeric">Amount</th><th scope="col" class="numeric">Everyday spending</th><th scope="col" class="numeric">End of day</th></tr></thead>
                            <tbody>
                                @foreach ($rows as $day)
                                    @php
                                        $isLow = $day['date'] === $one->low['date'];
                                        $below = $one->warns && $day['end']->compareTo($one->cushion) < 0;
                                    @endphp
                                    @if (count($waiting = $assumed($day)) > 1)
                                        <tr @class(['day-row', 'row-low' => $isLow])>
                                            <th scope="row">{{ Show::shortDay($day['date']) }}@if ($isLow) (lowest)@endif</th>
                                            <td colspan="2">
                                                <details class="due-more day-more">
                                                    <summary>{{ count($waiting) }} expected dates not seen yet, assumed tomorrow</summary>
                                                    <ul>
                                                        @foreach ($waiting as $event)
                                                            <li><span>{{ $event->name }}<span class="ev-note">{{ $event->note() }}</span></span><span class="amount">{{ $event->amount->format() }}</span></li>
                                                        @endforeach
                                                    </ul>
                                                </details>
                                            </td>
                                            <td class="numeric"><span class="amount">{{ $day['everyday']->format() }}</span></td>
                                            <td class="numeric"><span @class(['amount', 'below-line' => $below])>{{ $day['end']->format() }}</span></td>
                                        </tr>
                                        @foreach ($others($day) as $event)
                                            <tr class="same-day">
                                                <th scope="row"><span class="visually-hidden">{{ Show::shortDay($day['date']) }}</span></th>
                                                <td>{{ $event->name }}@if ($event->note() !== null)<span class="ev-note">{{ $event->note() }}</span>@endif</td>
                                                <td class="numeric"><span class="amount">{{ $event->amount->format() }}</span></td>
                                                <td class="numeric"></td>
                                                <td class="numeric"></td>
                                            </tr>
                                        @endforeach
                                        @continue
                                    @endif
                                    @forelse ($day['events'] as $i => $event)
                                        <tr @class(['row-low' => $isLow && $i === 0, 'same-day' => $i > 0])>
                                            <th scope="row">@if ($i === 0){{ Show::shortDay($day['date']) }}@if ($isLow) (lowest)@endif @else<span class="visually-hidden">{{ Show::shortDay($day['date']) }}</span>@endif</th>
                                            <td>{{ $event->name }}@if ($event->note() !== null)<span class="ev-note">{{ $event->note() }}</span>@endif</td>
                                            <td class="numeric"><span class="amount">{{ $event->amount->format() }}</span></td>
                                            @if ($i === 0)
                                                <td class="numeric"><span class="amount">{{ $day['everyday']->format() }}</span></td>
                                                <td class="numeric"><span @class(['amount', 'below-line' => $below])>{{ $day['end']->format() }}</span></td>
                                            @else
                                                <td class="numeric"></td>
                                                <td class="numeric"></td>
                                            @endif
                                        </tr>
                                    @empty
                                        <tr @class(['row-low' => $isLow])>
                                            <th scope="row">{{ Show::shortDay($day['date']) }}@if ($isLow) (lowest)@endif</th>
                                            <td><span class="muted">Nothing expected</span></td>
                                            <td class="numeric"></td>
                                            <td class="numeric"><span class="amount">{{ $day['everyday']->format() }}</span></td>
                                            <td class="numeric"><span @class(['amount', 'below-line' => $below])>{{ $day['end']->format() }}</span></td>
                                        </tr>
                                    @endforelse
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <ul class="event-list" aria-label="{{ $one->account->name }}: {{ $every ? 'every day' : 'the days with something on them' }}">
                    @foreach ($rows as $day)
                        <li>
                            <span class="ev-day"><span>{{ Show::shortDay($day['date']) }}@if ($day['date'] === $one->low['date']) (lowest)@endif</span><span @class(['amount', 'below-line' => $one->warns && $day['end']->compareTo($one->cushion) < 0])>{{ $day['end']->format() }}</span></span>
                            <ul>
                                @if ($folded = count($waiting = $assumed($day)) > 1)
                                    <li class="day-fold">
                                        <details class="due-more day-more">
                                            <summary>{{ count($waiting) }} expected dates not seen yet, assumed tomorrow</summary>
                                            <ul>
                                                @foreach ($waiting as $event)
                                                    <li><span>{{ $event->name }}<span class="ev-note">{{ $event->note() }}</span></span><span class="amount">{{ $event->amount->format() }}</span></li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    </li>
                                @endif
                                @foreach ($folded ? $others($day) : $day['events'] as $event)
                                    <li><span>{{ $event->name }}@if ($event->note() !== null)<span class="ev-note">{{ $event->note() }}</span>@endif</span><span class="amount">{{ $event->amount->format() }}</span></li>
                                @endforeach
                                @if ($projection->everyday)
                                    <li><span>Everyday spending</span><span class="amount">{{ $day['everyday']->format() }}</span></li>
                                @endif
                            </ul>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="panel" aria-labelledby="cf-line">
                <div class="panel-heading"><div><h2 id="cf-line">Cushion and warning</h2></div></div>
                @cannot('change-household')
                    <p>The cushion is <strong class="amount">{{ $one->cushion->format() }}</strong>. The warning about this account is {{ $one->warns ? 'on' : 'off' }}.</p>
                @endcannot
                @can('change-household')
                <form class="controls" method="post" action="{{ route('cash-flow.line', $one->account) }}" novalidate>
                    @csrf
                    @foreach ($query as $k => $v)
                        <input type="hidden" name="back[{{ $k }}]" value="{{ $v }}">
                    @endforeach
                    <div class="field">
                        <label for="cushion">Cushion</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="cushion" name="cushion" type="text" inputmode="decimal" value="{{ old('cushion', $one->cushion->toPlainString()) }}" aria-describedby="cushion-help{{ $errors->has('cushion') ? ' cushion-error' : '' }}" @error('cushion') aria-invalid="true" @enderror></div>
                        <p class="help" id="cushion-help">The warning says when a day's balance goes below it. $0.00 means below zero.</p>
                        @error('cushion')<p class="error" id="cushion-error">{{ $message }}</p>@enderror
                    </div>
                    <label class="choice"><input type="checkbox" name="warn" value="1" @checked($one->warns)><span>Warn me about this account<span class="help">{{ $one->account->kind === AccountKind::Cash ? 'A cash account is left out of the warning unless this is on: its ATM top-ups are transfers and aren\'t projected.' : 'On for every account that isn\'t cash.' }}</span></span></label>
                    <button type="submit" class="button secondary">Save</button>
                </form>
                @endcan
            </section>
        @else
            <section class="panel" aria-labelledby="cf-table">
                <div class="panel-heading"><div><h2 id="cf-table">Every day, added up</h2></div></div>
                <div class="table-wrap">
                    <table class="report-table stack-table">
                        <caption class="visually-hidden">Each day's end-of-day balance, {{ count($projection->accounts) === 1 ? 'the account' : 'the accounts added up' }}</caption>
                        <thead><tr><th scope="col">Date</th>@foreach ($projection->accounts as $p)<th scope="col" class="numeric">{{ $p->account->name }}</th>@endforeach<th scope="col" class="numeric">Added up</th></tr></thead>
                        <tbody>
                            @foreach ($projection->all as $i => $day)
                                <tr @class(['row-low' => $day['date'] === $projection->allLow['date']])>
                                    <th scope="row">{{ Show::shortDay($day['date']) }}@if ($day['date'] === $projection->allLow['date']) (lowest)@endif</th>
                                    @foreach ($projection->accounts as $p)<td class="numeric" data-label="{{ $p->account->name }}"><span class="amount">{{ $p->days[$i]['end']->format() }}</span></td>@endforeach
                                    <td class="numeric main-amount" data-label="Added up"><span class="amount">{{ $day['end']->format() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <details class="how panel">
            <summary>How Keep works this out</summary>
            <ol>
                <li>The start: each included account's balance at the end of today ({{ Show::list(array_map(fn ($p) => $p->start->format(), $projection->accounts)) }}).</li>
                <li>Confirmed, active bills, subscriptions, income and transfers on their expected dates, from tomorrow. A transfer to an account not included (a card's autopay, a loan payment, savings) is money out; one between two included accounts moves the money from one to the other. An item's end date and a skipped occurrence are respected.</li>
                <li>An overdue occurrence from the last {{ App\Plan\CashFlow\CashFlow::OVERDUE_DAYS }} days is assumed to happen tomorrow, and says so. Older ones are listed, not counted.</li>
                <li>One-time expected items on their dates, until they are linked to what paid them.</li>
                @if ($projection->everyday)
                    @php $ev = array_values(array_filter($projection->accounts, fn ($p) => $p->everyday !== null)); @endphp
                    <li>Everyday spending: money out over the last {{ App\Plan\CashFlow\CashFlow::EVERYDAY_DAYS }} days ending yesterday{{ '' }}@if ($ev !== []) ({{ Show::monthDay($ev[0]->everyday->start) }} to {{ Show::monthDay($ev[0]->everyday->end) }})@endif that isn't a transfer, a bill's payment or a one-time item's payment, refunds not netted, spread evenly: {{ Show::list(array_map(fn ($p) => $p->everyday->total->format().' for '.$p->account->name, $ev)) }}. Through day d it is the total × d ÷ the days, half up, so the days add up exactly.</li>
                @else
                    <li>Everyday spending is switched off: only what you've confirmed is counted.</li>
                @endif
            </ol>
            <p>Not counted: proposals Keep hasn't had confirmed, budgets, pending card charges, interest on savings, and transfers with no item behind them{{ '' }}@if ($left['count'] > 0) ({{ Show::count($left['count'], 'transfer') }} out of the included accounts in the last {{ App\Plan\CashFlow\CashFlow::EVERYDAY_DAYS }} days, {{ $left['total']->abs()->format() }}, such as a card paid by hand or the ATM)@endif. A cash account's ATM top-ups are transfers and aren't projected.</p>
        </details>

        <p class="muted small"><x-change-link href="{{ route('cash-flow.choose') }}">Choose the accounts cash flow counts</x-change-link></p>
    </div>
@endsection

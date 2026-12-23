@extends('anvil-ui::layouts.app')

{{--
    Plan › Debt, a plan worked out (Keep 0.4, plan section D, X10 to X12; mockups XM24 to
    XM27): the debts without terms; the start date, the extra amount, the debts in it and
    the order; the three orders side by side with minimums only as a baseline; keeping
    the plan to track it; the total owed by month as a chart with its sentence and table;
    your own order moved with buttons (no script); how it is worked out. The form is
    sent with GET: working a plan out stores nothing until "Keep this plan".
      draft     App\Plan\Debt\Draft
      missing   the debts owed today with no terms
      active    the plan tracked now, or null
      explicit  true on /plan/debt/new (a plan tracked already, or "Start again")
      chart     App\Plan\PlanChart::line() of the order chosen and minimums only, or null
      names     account id => name
--}}

@use('App\Http\Controllers\DebtController')
@use('App\Plan\Debt\Order')
@use('App\Plan\Debt\Planner')
@use('App\Plan\Debt\TermsText')
@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Debt')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@php
    $action = $explicit ? route('plan.debt.new') : route('plan.debt');
    $withTerms = array_values(array_filter($draft->candidates, fn ($c) => $c['terms'] !== null));
    $chosen = $draft->chosen();
    $label = Planner::orderLabel($draft->order);
    $first = Month::next(Month::of($draft->startsOn));
    $promos = array_values(array_filter($draft->debts, fn ($d) => $d->terms->promoUntil !== null));
    $changing = array_values(array_filter($draft->debts, fn ($d) => $d->terms->rateCanChange));
    $err = $draft->errors;
    $hidden = function (array $skip = []) use ($draft) {
        $q = $draft->query();
        $out = [];
        foreach ($q as $k => $v) {
            if (in_array($k, $skip, true)) continue;
            foreach ((array) $v as $one) $out[] = [is_array($v) ? $k.'[]' : $k, $one];
        }
        return $out;
    };
@endphp

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($missing !== [])
            @include('plan.debt-missing', ['owed' => $draft->candidates])
        @endif

        @if ($active !== null)
            <div class="notice info" role="status">
                <strong>You are tracking {{ $active->name }}.</strong>
                Keeping a new plan sets that one aside: it is kept, read-only, and listed. <a href="{{ route('plan.debt') }}">Back to the plan you track</a>
            </div>
        @endif

        @if ($draft->candidates === [])
            <p>No loan or card owes money at the end of today, so there is nothing to work out.</p>
        @endif

        @if ($withTerms !== [])
            <section class="panel" aria-labelledby="dp-form">
                <div class="panel-heading"><div><p class="eyebrow">A new plan</p><h2 id="dp-form">Your debts and the monthly amount</h2></div></div>
                <form method="get" action="{{ $action }}" class="stack" novalidate>
                    <input type="hidden" name="shown" value="1">
                    @foreach ($draft->own as $id)
                        <input type="hidden" name="own[]" value="{{ $id }}">
                    @endforeach
                    <div class="form-grid">
                        <div class="field">
                            <label for="d-start">Starts on</label>
                            <input id="d-start" name="starts_on" type="date" value="{{ $draft->startsOn }}" max="{{ $today }}" aria-describedby="d-start-help{{ isset($err['starts_on']) ? ' d-start-error' : '' }}" @if (isset($err['starts_on'])) aria-invalid="true" @endif>
                            <p class="help" id="d-start-help">{{ DebtController::gap($draft->startsOn) }}</p>
                            @if (isset($err['starts_on']))<p class="error" id="d-start-error">{{ $err['starts_on'] }}</p>@endif
                        </div>
                        <div class="field">
                            <label for="d-extra">Extra each month</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="d-extra" name="extra" type="text" inputmode="decimal" value="{{ $draft->extraTyped }}" placeholder="0.00" autocomplete="off" aria-describedby="d-extra-help{{ isset($err['extra']) ? ' d-extra-error' : '' }}" @if (isset($err['extra'])) aria-invalid="true" @endif></div>
                            <p class="help" id="d-extra-help">@if ($chosen !== null){{ Month::name($first) }}'s minimums {{ $chosen->months[0]->minimums->format() }} + extra = {{ $chosen->budget->format() }} a month, fixed for the whole plan.@else Month 1's minimums plus this, fixed for the whole plan.@endif $0.00 is allowed.</p>
                            @if (isset($err['extra']))<p class="error" id="d-extra-error">{{ $err['extra'] }}</p>@endif
                        </div>
                    </div>
                    <fieldset class="choice-list" @if (isset($err['debts'])) aria-describedby="d-debts-error" @endif>
                        <legend>Debts in the plan</legend>
                        @foreach ($withTerms as $c)
                            <label class="choice"><input type="checkbox" name="debts[]" value="{{ $c['account']->id }}" @checked(in_array($c['account']->id, $draft->chosen, true))><span>{{ $c['account']->name }} <span class="muted">{{ $c['owed']->format() }} owed today</span></span></label>
                        @endforeach
                        @if (isset($err['debts']))<p class="error" id="d-debts-error">{{ $err['debts'] }}</p>@endif
                    </fieldset>
                    <fieldset class="inline-choices">
                        <legend>Order</legend>
                        @foreach (Order::cases() as $o)
                            <label class="choice"><input type="radio" name="order" value="{{ $o->value }}" @checked($draft->order === $o)><span>{{ Planner::orderLabel($o) }}</span></label>
                        @endforeach
                    </fieldset>
                    <div class="form-actions"><button type="submit" class="button primary">Work it out</button></div>
                </form>
            </section>

            @foreach ($draft->left as $l)
                <div class="notice info" role="status"><strong>{{ $l['account']->name }} is left out:</strong> {{ $l['why'] }}.</div>
            @endforeach

            @if ($chosen !== null)
                @foreach ($promos as $d)
                    <div class="notice info" role="status"><strong>{{ $d->name }}: {{ TermsText::promotion($d->terms) }}, then {{ TermsText::percent($d->terms->aprMilli) }}.</strong> If this promotion has deferred interest, ask your lender: Keep doesn't model interest charged back.</div>
                @endforeach
                @foreach ($changing as $d)
                    <p class="muted small">{{ $d->name }}'s rate can change: the plan takes {{ TermsText::percent($d->terms->aprMilli) }} as constant.</p>
                @endforeach
                @include('plan.debt-warnings', ['schedule' => $chosen, 'label' => $label])

                <section class="panel" aria-labelledby="dp-cmp">
                    <div class="panel-heading"><div><p class="eyebrow">From {{ Show::day($draft->startsOn) }}</p><h2 id="dp-cmp">The three orders side by side</h2></div><a href="{{ route('plan.debt.schedule', $draft->query()) }}">The schedule, month by month</a></div>
                    <div class="compare">
                        @foreach ([Order::Snowball->value, Order::Avalanche->value, Order::Custom->value, 'minimums'] as $key)
                            @php
                                $s = $draft->schedules[$key];
                                $isChosen = $key === $draft->order->value;
                            @endphp
                            <article @class(['compare-card', 'is-chosen' => $isChosen])>
                                <h3>{{ $key === 'minimums' ? 'Minimums only' : Planner::orderLabel(Order::from($key)) }}@if ($isChosen) <span class="status chip accent">Your choice</span>@endif</h3>
                                <p class="order-line">{{ implode(' → ', array_map(fn ($k) => $names[$k] ?? '', $s->order())) }}</p>
                                <dl class="facts">
                                    <dt>A month</dt><dd>{{ $s->budget->format() }}@if ($key === 'minimums')<span class="help">Falls as each debt is paid off</span>@endif</dd>
                                    <dt>Debt-free</dt><dd>@if ($s->neverEnds)Never, at this payment @else{{ Show::count((int) $s->monthsToDebtFree(), 'month') }}, {{ DebtController::short((string) $s->debtFreeMonth()) }}@endif</dd>
                                    <dt>Interest</dt><dd>{{ $s->totalInterest->format() }}@if ($s->neverEnds)<span class="help">Until it stops</span>@endif</dd>
                                    <dt>Paid in all</dt><dd>{{ $s->totalPaid->format() }}</dd>
                                </dl>
                            </article>
                        @endforeach
                    </div>
                    <p class="muted small">Your own order: {{ implode(', ', array_map(fn ($k) => $names[$k] ?? '', $draft->schedules[Order::Custom->value]->order())) }}. <a href="#dp-own">Change it</a>. The same monthly amount in each of the three; minimums only is shown as a baseline.</p>
                    <form method="post" action="{{ route('plan.debt.store') }}" class="stack-sm">
                        @csrf
                        @foreach ($hidden() as [$name, $value])
                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                        @endforeach
                        <p>Keep this plan ({{ $label }}, from {{ Show::shortDay($draft->startsOn) }}, {{ $chosen->budget->format() }} a month) and track it against your payments from {{ Month::label($first) }}.@if ($active !== null) {{ $active->name }} is set aside, kept and listed.@endif</p>
                        <div class="form-actions"><button type="submit" class="button primary">Keep this plan</button></div>
                    </form>
                </section>

                <section class="panel" aria-labelledby="dp-chart">
                    <div class="panel-heading"><div><p class="eyebrow">Total owed</p><h2 id="dp-chart">Month by month</h2></div></div>
                    @include('plan.chart', [
                        'chart' => $chart,
                        'id' => 'owed',
                        'legend' => [['line', $label.', your choice'], ['dotted', 'Minimums only']],
                        'caption' => 'The total owed on the '.Show::count(count($draft->debts), 'debt').' at the start and at each month end.',
                        'table' => 'owed-table',
                    ])
                </section>

                @include('plan.debt-owed-table', ['schedule' => $chosen, 'minimums' => $draft->schedules['minimums'], 'label' => $label])

                <section class="panel" aria-labelledby="dp-own">
                    <div class="panel-heading"><div><p class="eyebrow">Your own order</p><h2 id="dp-own">Move a debt up or down</h2><p class="muted small">Moving one chooses your own order.</p></div></div>
                    <form method="get" action="{{ $action }}#dp-own">
                        @foreach ($hidden(['order']) as [$name, $value])
                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                        @endforeach
                        <input type="hidden" name="order" value="{{ Order::Custom->value }}">
                        @php $own = array_values(array_filter($draft->own, fn ($id) => isset($draft->debts[$id]))); @endphp
                        <ol class="order-list">
                            @foreach ($own as $i => $id)
                                <li>
                                    <div class="order-row">
                                        <span>{{ $names[$id] ?? '' }} <span class="muted">{{ $draft->debts[$id]->owed->format() }}</span></span>
                                        <span class="cluster">
                                            @if ($i > 0)<button type="submit" class="button secondary" name="move" value="up-{{ $id }}" aria-label="Move {{ $names[$id] ?? '' }} up">Up</button>@endif
                                            @if ($i < count($own) - 1)<button type="submit" class="button secondary" name="move" value="down-{{ $id }}" aria-label="Move {{ $names[$id] ?? '' }} down">Down</button>@endif
                                        </span>
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    </form>
                </section>
            @endif

            @include('plan.debt-how')
        @endif

        @include('plan.debt-earlier')
    </div>
@endsection

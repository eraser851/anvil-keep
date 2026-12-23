@extends('anvil-ui::layouts.app')

@use('App\Invest\LotMethod')
@use('App\Invest\Term')
@use('App\Support\Show')

{{--
    A holding (Keep 0.5, plan section I, "A holding"; mockups holding-lots and
    holding-average): one security in one investment account on a day. The four figures,
    how the account's sales take its lots (and since when that is fixed, Keep's own rule),
    the open lots with their basis, value, gain and the term if sold on the day, the value
    at each month end as a chart with its sentence and its table, and the holding's
    activity. Every figure is App\Invest\HoldingDetail's.
      account; security; holding  HoldingDetail::of(); date; rows  the activity's list rows
      chart  HoldingDetail::chart() or null
--}}

@php
    $v = $holding['value'];
    $sym = $holding['symbol'];
    $isToday = $date === App\Support\DateOnly::today()->format('Y-m-d');
    $average = $holding['method'] === LotMethod::Average;
    $lotCount = count($holding['lots']);
@endphp

@section('title', $sym.' in '.$account->name)
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        <p><a href="{{ route('plan.investments', ['date' => $date]) }}">Back to Holdings</a></p>

        <form class="controls" method="get" action="{{ route('plan.investments.holding', [$account, $security]) }}" novalidate>
            <x-anvil-ui::field name="date" label="Values on" type="date" :value="old('date', $date)" />
            <button type="submit" class="button secondary">Show</button>
        </form>

        <p class="lead">
            {{ $holding['name'] }} · {{ mb_strtolower($security->type->label()) }} · in {{ $account->name }}@if ($account->tax_advantaged) (tax-advantaged)@endif · values on {{ Show::day($date) }}@if ($v->price !== null) at {{ $v->price->format() }}@endif
            @if ($security->retired_at !== null) · retired @endif
        </p>

        <dl class="figure-row">
            <div><dt>Quantity</dt><dd>{{ Show::quantity($v->quantity) }}<small>{{ $lotCount === 0 ? 'Nothing held on '.Show::shortDay($date) : 'In '.Show::count($lotCount, 'open lot') }}</small></dd></div>
            <div><dt>Value</dt><dd><span class="amount">{{ $v->value->format() }}</span><small>@if ($v->price === null){{ 'At cost: never priced' }}@elseif ($v->oldPrice)<span class="flag-mark chip warn">Price from {{ Show::shortDay($v->priceDate) }}</span>@else{{ 'At '.$v->price->format().', '.Show::monthDay($v->priceDate) }}@endif</small></dd></div>
            <div><dt>Open basis</dt><dd>@if ($v->basisOpen === null)<span class="flag-mark chip warn">Basis missing</span><small>Some shares came in with "basis unknown"</small>@else<span class="amount">{{ $v->basisOpen->format() }}</span><small>{{ $average ? 'One pool, shared by quantity' : 'What the open lots cost' }}</small>@endif</dd></div>
            <div><dt>Gain or loss</dt><dd>@if ($v->gain === null)<span class="muted">Not worked out</span><small>The basis is missing</small>@else<span class="amount">{{ $v->gain->formatSigned() }}</span><small>@if ($v->gainPercent === null)No percent{{ $v->price === null ? ': never priced' : '' }}@else{{ $v->gainPercent }}% of the basis, not sold @endif</small>@endif</dd></div>
        </dl>

        @if ($v->oldPrice)
            <div class="notice info" role="note">
                {{ $sym }}'s latest price is from {{ Show::shortDay($v->priceDate) }}. Valued at {{ $v->price->format() }} each.
                @can('change-household')<a href="{{ route('plan.investments.prices', ['security' => $security->id]) }}">Add a price for {{ Show::shortDay($date) }}</a>@endcan
            </div>
        @elseif ($v->price === null && $lotCount > 0)
            <div class="notice info" role="note">
                {{ $holding['name'] }} ({{ $sym }}) has never been priced, so it is valued at {{ $v->basisOpen === null ? 'the basis that is known' : 'its cost' }}.
                @can('change-household')<a href="{{ route('plan.investments.prices', ['security' => $security->id]) }}">Add a price</a>@endcan
            </div>
        @endif

        <section class="panel" aria-labelledby="hm-title">
            <div class="panel-heading"><div><p class="eyebrow">How lots are used</p><h2 id="hm-title">{{ ucfirst(App\Invest\HoldingMethods::words($holding['method'])) }}</h2></div></div>
            @if ($average)
                <p><strong>Average cost:</strong> the open lots share one basis per share, the pool's basis ÷ its shares, kept exact. A sale's basis is that × the shares sold, rounded to the cent; the pool keeps the rest. For the term, the oldest shares count as sold first.@if ($holding['fixed_on'] !== null) <strong>Fixed since the first sale, {{ Show::shortDay($holding['fixed_on']) }}.</strong>@endif</p>
                <p class="muted small">Average cost is offered for funds only. Fixing the method after a sale is Keep's own rule, not a tax rule; tax rules allow a change away from average cost going forward, which a later version may allow.</p>
            @else
                <p>
                    @if ($holding['method'] === LotMethod::Chosen)
                        A sale uses the lots you choose on it; a sale with none chosen, such as one imported from a file, uses the oldest lots first until you choose.
                    @else
                        A sale uses the oldest lots first, unless you choose the lots on that sale{{ $holding['chosen_sales'] === [] ? '' : ', as the '.(count($holding['chosen_sales']) === 1 ? 'sale' : 'sales').' of '.Show::list(array_map(fn ($d) => Show::shortDay($d), $holding['chosen_sales'])).' did' }}.
                    @endif
                    @if ($holding['fixed_on'] !== null)<strong>Fixed since the first sale, {{ Show::shortDay($holding['fixed_on']) }}.</strong>@endif
                </p>
                <p class="muted small">This is Keep's own rule, to keep the record simple; it is not a tax rule. Tax rules let you name lots sale by sale, which "Choose lots" does, and a later version of Keep may allow a change of method.</p>
            @endif
            @if ($holding['fixed_on'] === null)
                <p class="muted small">No sale yet, so the method can still change{{ '' }}@can('change-household'): <a href="{{ route('accounts.edit', $account) }}">How sales take lots, on {{ $account->name }}'s page</a>@endcan.</p>
            @endif
        </section>

        <section class="panel" aria-labelledby="hl-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Open lots</p>
                    <h2 id="hl-title">{{ $average ? 'Lots, sharing the pool' : 'Lots' }}</h2>
                    <p class="muted small">
                        @if ($average)The lots keep their dates (for the term) and share the pool's basis by quantity. @endif
                        Each lot's value is its quantity × the price, rounded to the cent. The holding's value is its whole quantity × the price, rounded once, so it can differ from the lots' sum by a cent.
                        "Term if sold": long when sold later than one year after the day acquired (<a href="{{ route('plan.investments.gains.how') }}#gh-term">how Keep works out the term</a>).
                    </p>
                </div>
            </div>
            @if ($lotCount === 0)
                <p class="muted">No lot was open on {{ Show::shortDay($date) }}.</p>
            @else
                <div class="table-wrap" role="region" aria-labelledby="hl-cap" tabindex="0">
                    <table class="lot-table two-line qf-18">
                        <caption id="hl-cap" class="visually-hidden">{{ $sym }} in {{ $account->name }}: each open lot on {{ Show::shortDay($date) }}</caption>
                        <thead><tr><th scope="col">Acquired</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">{{ $v->price === null ? 'Value' : 'Value at '.$v->price->format() }}</th><th scope="col" class="numeric">Gain or loss (− for a loss)</th><th scope="col">Term if sold {{ $isToday ? 'today' : 'on '.Show::monthDay($date) }}</th></tr></thead>
                        <tbody>
                            @foreach ($holding['lots'] as $row)
                                @php $lot = $row['lot']; @endphp
                                <tr>
                                    <th scope="row"><time datetime="{{ $lot->acquiredOn }}">{{ Show::shortDay($lot->acquiredOn) }}</time>@if ($row['origin'] !== '')<span class="label-note">{{ $row['origin'] }}</span>@endif</th>
                                    <td class="numeric" data-label="Quantity">{{ Show::quantity($lot->quantityOpen) }}</td>
                                    <td class="numeric" data-label="Basis">@if ($lot->basisOpen === null)<span class="flag-mark chip warn">Basis unknown</span>@else<span class="amount">{{ $lot->basisOpen->format() }}</span>@if ($average)<span class="label-note">Its share of the pool</span>@endif @endif</td>
                                    <td class="numeric lead-cell" data-label="Value">@if ($row['value'] === null)<span class="muted">No price</span>@else<span class="amount">{{ $row['value']->format() }}</span>@endif</td>
                                    <td class="numeric" data-label="Gain or loss">@if ($row['gain'] === null)<span class="muted">—</span>@else<span class="amount">{{ $row['gain']->formatSigned() }}</span>@endif</td>
                                    <td data-label="Term">@if ($row['term'] === Term::Long)<span class="term">Long</span>@else<span class="term">Short</span>@endif<span class="label-note">One year on {{ Show::shortDay($row['anniversary']) }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="total-row">
                                <th scope="row">The holding</th>
                                <td class="numeric" data-label="Quantity">{{ Show::quantity($v->quantity) }}</td>
                                <td class="numeric" data-label="Basis">@if ($v->basisOpen === null)<span class="flag-mark chip warn">Basis missing</span>@else<span class="amount">{{ $v->basisOpen->format() }}</span>@endif</td>
                                <td class="numeric lead-cell" data-label="Value"><span class="amount">{{ $v->value->format() }}</span>@if ($v->price === null)<span class="label-note">At cost</span>@endif</td>
                                <td class="numeric" data-label="Gain or loss">@if ($v->gain === null)<span class="muted">Not worked out</span>@else<span class="amount">{{ $v->gain->formatSigned() }}</span>@endif</td>
                                <td data-label="Percent">@if ($v->gainPercent === null)<span class="muted">—</span>@else<span class="pct">{{ $v->gainPercent }}%</span>@endif</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>

        @if ($chart !== null)
            <section class="panel" aria-labelledby="hc-title">
                <div class="panel-heading"><div><p class="eyebrow">Since {{ Show::shortDay($holding['months'][0]['date']) }}</p><h2 id="hc-title">Value over time</h2></div></div>
                @include('plan.chart', [
                    'chart' => $chart,
                    'id' => 'hv',
                    'legend' => array_values(array_filter([['line', 'Value at each month end'], $chart['basis'] ? ['dotted', 'Open basis'] : null])),
                    'caption' => 'Each point is a month end (the last is '.Show::shortDay($date).'), at the latest price on or before it.',
                    'table' => 'hv-table',
                ])
            </section>
        @endif

        @if ($holding['months'] !== [])
            <section class="panel" aria-labelledby="hv-table">
                <div class="panel-heading"><div><h2 id="hv-table">Value at each month end</h2></div></div>
                <div class="table-wrap" role="region" aria-labelledby="hv-table" tabindex="0">
                    <table class="report-table two-line qf-18">
                        <caption class="visually-hidden">{{ $sym }} in {{ $account->name }}: quantity, price, value and open basis at each month end</caption>
                        <thead><tr><th scope="col">Month end</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Price</th><th scope="col" class="numeric">Value</th><th scope="col" class="numeric">Open basis</th></tr></thead>
                        <tbody>
                            @foreach ($holding['months'] as $m)
                                @php $mv = $m['value']; @endphp
                                <tr @class(['is-flagged' => $mv->oldPrice])>
                                    <th scope="row">{{ Show::shortDay($m['date']) }}</th>
                                    <td class="numeric" data-label="Quantity">{{ Show::quantity($mv->quantity) }}</td>
                                    <td class="numeric" data-label="Price">@if ($mv->price === null)<span class="muted">No price</span>@else<span class="price">{{ $mv->price->format() }}</span>@if ($mv->oldPrice)<span class="label-note"><span class="flag-mark chip warn">Price from {{ Show::monthDay($mv->priceDate) }}</span></span>@endif @endif</td>
                                    <td class="numeric lead-cell" data-label="Value"><span class="amount">{{ $mv->value->format() }}</span>@if ($mv->price === null && $mv->quantity->isPositive())<span class="label-note">At cost</span>@endif</td>
                                    <td class="numeric" data-label="Open basis">@if ($mv->basisOpen === null)<span class="flag-mark chip warn">Basis missing</span>@else<span class="amount">{{ $mv->basisOpen->format() }}</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="panel" aria-labelledby="ha-title">
            <div class="panel-heading">
                <div><p class="eyebrow">Activity</p><h2 id="ha-title">{{ $sym }} in {{ $account->name }}</h2></div>
                <a href="{{ route('plan.investments.activity', ['account' => $account->id, 'security' => $security->id]) }}">Open in Activity</a>
            </div>
            <div class="table-wrap" role="region" aria-labelledby="ha-cap" tabindex="0">
                <table class="act-table two-line">
                    <caption id="ha-cap" class="visually-hidden">Every {{ $sym }} activity in {{ $account->name }}, oldest first</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col">Kind</th><th scope="col">Security</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Cash</th><th scope="col">What it does to the lots</th><th scope="col"><span class="visually-hidden">Change</span></th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row"><time datetime="{{ $row['date'] }}">{{ Show::shortDay($row['date']) }}</time></th>
                                <td data-label="Kind">{{ $row['label'] }}</td>
                                <td data-label="Security">@if ($row['symbol'] !== null)<span class="sym">{{ $row['symbol'] }}</span>@else<span class="muted">—</span>@endif</td>
                                <td class="numeric" data-label="Quantity">{{ Show::quantity($row['quantity']) }}</td>
                                <td class="numeric lead-cell" data-label="Cash">@forelse ($row['cash'] as $amount)<span class="amount">{{ $amount->formatSigned() }}</span>@if (! $loop->last)<br>@endif @empty<span class="muted">No cash</span>@endforelse</td>
                                <td class="wide-cell" data-label="Lots">{{ $row['lots'] }}</td>
                                <td data-label=""><x-change-link href="{{ route('plan.investments.activity.edit', $row['edit_id']) }}">Change<span class="visually-hidden"> the {{ mb_strtolower($row['label']) }} of {{ Show::shortDay($row['date']) }}</span></x-change-link></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    @include('partials.advice-foot')
@endsection

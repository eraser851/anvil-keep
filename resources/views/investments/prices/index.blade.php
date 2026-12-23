@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Invest\Prices')

{{--
    Plan › Investments › Prices (Keep 0.5, plan section F and step 9, mockups YM33 and YM34):
    the latest price of each security with its day and where it came from (a security never
    priced is flagged: valued at cost), one security's prices with each month end that has
    none (a day valued then uses the latest price before it), and a price by hand.
      securities  every security; latest  [security id => [date, price, source]]
      chosen      the security whose prices are shown, or null; history  its rows
      anyPrice    whether any price is stored; today  YYYY-MM-DD
--}}

@section('title', 'Prices')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@if ($anyPrice)
    @section('actions')
        <x-change-link class="button secondary" href="{{ route('plan.investments.prices.import') }}">Import a price file</x-change-link>
        <x-change-link class="button secondary" href="{{ route('plan.investments.prices.import', ['kind' => 'positions']) }}">Import a positions file</x-change-link>
    @endsection
@endif

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        @if (! $anyPrice)
            <x-empty-state illustration="imports" title="No prices yet" viewer="Until a security has a price, it is valued at what it cost, labelled “at cost”.">
                Until a security has a price, it is valued at what it cost, labelled "at cost". Keep never looks prices up on the internet: type one, or import a price file or your broker's positions file.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('plan.investments.prices.import') }}">Import a price file</x-change-link>
                    <x-change-link class="button secondary" href="{{ route('plan.investments.prices.import', ['kind' => 'positions']) }}">Import a positions file</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-labelledby="pl-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">Latest</p>
                        <h2 id="pl-title">The latest price of each</h2>
                        <p class="muted small">Typed by hand, from a price file, or set by a positions file. Keep makes no network call for prices.</p>
                    </div>
                </div>
                <div class="table-wrap" role="region" aria-labelledby="pl-cap" tabindex="0">
                    <table class="price-table two-line">
                        <caption id="pl-cap" class="visually-hidden">Each security's latest price, its date and where it came from</caption>
                        <thead><tr><th scope="col">Security</th><th scope="col" class="numeric">Latest price</th><th scope="col">On</th><th scope="col">From</th></tr></thead>
                        <tbody>
                            @foreach ($securities as $s)
                                @php $l = $latest[$s->id] ?? null; @endphp
                                @if ($l === null)
                                    <tr class="is-flagged">
                                        <th scope="row"><span class="sym">{{ $s->symbol }}</span><span class="sec-name">{{ $s->name }}</span></th>
                                        <td class="numeric lead-cell" data-label="Latest price"><span class="flag-mark chip warn">No price</span></td>
                                        <td data-label="On"><span class="muted">Never priced: valued at cost</span></td>
                                        <td data-label="From">—</td>
                                    </tr>
                                @else
                                    <tr>
                                        <th scope="row"><span class="sym">{{ $s->symbol }}</span><span class="sec-name">{{ $s->name }}</span></th>
                                        <td class="numeric lead-cell" data-label="Latest price"><span class="price">{{ $l['price']->format() }}</span></td>
                                        <td data-label="On"><time datetime="{{ $l['date'] }}">{{ Show::shortDay($l['date']) }}</time></td>
                                        <td data-label="From">{{ Prices::sourceLabel($l['source']) }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($chosen !== null)
                <section class="panel" aria-labelledby="ph-title">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow">History</p>
                            <h2 id="ph-title">{{ $chosen->symbol }}'s prices</h2>
                            <p class="muted small">Each price Keep has, oldest first, and each month end from the first to the last that has none.</p>
                        </div>
                        <form method="get" action="{{ route('plan.investments.prices') }}" class="controls">
                            <div class="field">
                                <label for="ph-sec">Security</label>
                                <select id="ph-sec" name="security">
                                    @foreach ($securities as $s)
                                        <option value="{{ $s->id }}" @selected($s->id === $chosen->id)>{{ $s->symbol }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <button type="submit" class="button secondary">Show</button>
                        </form>
                    </div>
                    @if ($history === [])
                        <p class="muted">{{ $chosen->symbol }} has no price yet: it is valued at what it cost.</p>
                    @else
                        <div class="table-wrap" role="region" aria-labelledby="ph-cap" tabindex="0">
                            <table class="price-table two-line">
                                <caption id="ph-cap" class="visually-hidden">{{ $chosen->symbol }}'s prices, oldest first, with the month ends that have none</caption>
                                <thead><tr><th scope="col">Date</th><th scope="col" class="numeric">Price</th><th scope="col">From</th><th scope="col"><span class="visually-hidden">Change</span></th></tr></thead>
                                <tbody>
                                    @foreach ($history as $h)
                                        @if ($h['price'] === null)
                                            <tr class="is-flagged">
                                                <th scope="row"><time datetime="{{ $h['date'] }}">{{ Show::shortDay($h['date']) }}</time></th>
                                                <td class="numeric lead-cell" data-label="Price"><span class="flag-mark chip warn">None</span></td>
                                                <td data-label="From">Values on this day use {{ substr($h['uses'], 0, 4) === substr($h['date'], 0, 4) ? Show::monthDay($h['uses']) : Show::shortDay($h['uses']) }}'s</td>
                                                <td data-label=""></td>
                                            </tr>
                                        @else
                                            <tr>
                                                <th scope="row"><time datetime="{{ $h['date'] }}">{{ Show::shortDay($h['date']) }}</time></th>
                                                <td class="numeric lead-cell" data-label="Price"><span class="price">{{ $h['price']->format() }}</span></td>
                                                <td data-label="From">{{ Prices::sourceLabel($h['source']) }}</td>
                                                <td data-label=""><x-change-link href="{{ route('plan.investments.prices.edit', $h['id']) }}">Change<span class="visually-hidden"> the price of {{ Show::shortDay($h['date']) }}</span></x-change-link></td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            @endif
        @endif

        @can('change-household')
        <section class="panel" aria-labelledby="pa-title">
            <div class="panel-heading"><div><p class="eyebrow">By hand</p><h2 id="pa-title">Add a price</h2></div></div>
            @if ($securities->isEmpty())
                <p class="muted">Add a security first: <x-change-link href="{{ route('plan.investments.securities.create') }}">add a security</x-change-link>. Symbols are yours; Keep doesn't look them up.</p>
            @else
                <form method="post" action="{{ route('plan.investments.prices.store') }}" class="controls price-form" novalidate>
                    @csrf
                    @include('investments.select', ['name' => 'security', 'label' => 'Security', 'options' => $choosable->mapWithKeys(fn ($s) => [$s->id => $s->label()])->all(), 'selected' => old('security', ''), 'placeholder' => 'Choose a security or coin'])
                    <x-anvil-ui::field name="date" label="Date" type="date" :value="old('date', $today)" />
                    <x-anvil-ui::field name="price" label="Price" :value="old('price', '')" inputmode="decimal" autocomplete="off" help="Up to 12 decimal places." />
                    <button type="submit" class="button secondary">Add the price</button>
                </form>
            @endif
        </section>
        @endcan
    </div>
    @include('partials.advice-foot')
@endsection

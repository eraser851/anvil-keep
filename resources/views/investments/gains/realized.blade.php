@extends('anvil-ui::layouts.app')

{{--
    Plan › Investments › Gains › Realized (Keep 0.5, plan section H and step 11, mockups YM35
    and YM39): every sale piece, filtered by the year sold, the account and the term, with the
    wash-sale lines first and a CSV of what is shown. Every figure is the replay's.
      rows  Gains::pieces(); sales  how many sales they come from; any  whether there is a piece at all
      years; accounts  Holdings::accounts(); filters  [year, account, term]
--}}

@section('title', 'Gains')
@section('eyebrow', 'Plan')
@section('heading', 'Gains')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @if (! $any)
            <section class="panel" aria-label="Realized gains and losses">
            <div class="panel-heading">@include('investments.gains.tabs')</div>
            <x-empty-state illustration="no-results" title="No sales yet" plain>
                When you record a sale, a trade or a network fee, each lot it uses becomes a piece here, with its gain or loss and its term.
                <x-slot:actions>
                    <a class="button secondary" href="{{ route('plan.investments.gains.unrealized') }}">See unrealized gains</a>
                </x-slot:actions>
            </x-empty-state>
            </section>
        @else
            @include('investments.gains.wash-sales')
            <form class="controls" method="get" action="{{ route('plan.investments.gains') }}">
                <div class="field">
                    <label for="gf-year">Year sold</label>
                    <select id="gf-year" name="year">
                        <option value="">All years</option>
                        @foreach ($years as $y)
                            <option value="{{ $y }}" @selected($filters['year'] === $y)>{{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="gf-acct">Account</label>
                    <select id="gf-acct" name="account">
                        <option value="">Every investment account</option>
                        @foreach ($accounts as $a)
                            <option value="{{ $a->id }}" @selected($filters['account'] === $a->id)>{{ $a->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="gf-term">Term</label>
                    <select id="gf-term" name="term">
                        <option value="">Short and long</option>
                        <option value="short" @selected($filters['term'] === 'short')>Short</option>
                        <option value="long" @selected($filters['term'] === 'long')>Long</option>
                    </select>
                </div>
                <button type="submit" class="button secondary">Show</button>
            </form>

            <section class="panel" aria-labelledby="gr-title">
                <div class="panel-heading">
                    <div>
                        <h2 id="gr-title">Realized gains and losses</h2>
                        <p class="muted small">{{ App\Support\Show::count(count($rows), 'piece') }} from {{ App\Support\Show::count($sales, 'sale, trade or fee', 'sales, trades and fees') }}. A sale that used two lots has two pieces.</p>
                        @include('investments.gains.tabs')
                    </div>
                    @if ($rows !== [])
                        <a class="button secondary" href="{{ route('plan.investments.gains.export', array_filter($filters)) }}">Export as CSV</a>
                    @endif
                </div>
                @if ($rows === [])
                    <p class="muted">No sale piece matches these choices.</p>
                @else
                    @include('investments.gains.pieces', ['rows' => $rows, 'capId' => 'gr-cap', 'caption' => 'Every sale piece: one per lot a sale, a trade or a network fee used'])
                @endif
            </section>
        @endif
    </div>
    @include('partials.advice-foot')
@endsection

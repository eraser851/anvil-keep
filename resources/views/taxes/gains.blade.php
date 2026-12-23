@extends('anvil-ui::layouts.app')

{{--
    Taxes › Gains (Keep 0.6, plan section F, Z10; mockups gains, gains-empty): 0.5's realized
    gains for the tax year, read as they are (Plan › Investments › Gains is where they are
    worked out), by term with their totals, and what they leave out listed apart: a piece whose
    basis is missing and a piece in a tax-advantaged account. It opens with 0.5's first lines,
    always. A year with no sales says so and offers the latest year with one.
    Each piece carries its reference in the package's gains.csv (GNS, GNL, GNX).
      year, years, summary (Gains::summary), short, long, leftOut, otherYear, refs
--}}

@use('App\Support\Show')
@use('Illuminate\Support\Str')

@section('title', 'Gains in '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('taxes.year-pick', ['route' => 'taxes.gains', 'id' => 'g-year'])

        @if ($summary['counted'] === [] && $leftOut === [])
            <x-empty-state illustration="no-results" title="No sales in {{ $year }}">
                Sales recorded in Plan › Investments appear here by the year of the sale.
                @if ($otherYear !== null)
                    <x-slot:actions>
                        <a class="button secondary" href="{{ route('taxes.gains', ['year' => $otherYear]) }}">Show {{ $otherYear }}</a>
                    </x-slot:actions>
                @endif
            </x-empty-state>
        @else
            @include('investments.gains.wash-sales')
            <p class="lead">Realized gains of {{ $year }}, from Plan › Investments, by how long each piece was held. Not a tax form: your broker's year-end form is the authority.</p>
            <p class="muted small" data-sign-rule>Gains show with a plus and losses with a minus; net proceeds and basis are as recorded.</p>

            @foreach (['short' => ['Short term', 'Held one year or less.', $short], 'long' => ['Long term', 'Sold later than one year after the day acquired.', $long]] as $key => [$label, $help, $rows])
                @php $t = $summary[$key]; @endphp
                <section class="panel stack" aria-labelledby="g-{{ $key }}">
                    <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($t['pieces'], 'piece') }}</p><h2 id="g-{{ $key }}">{{ $label }}</h2><p class="muted small">{{ $help }}</p></div></div>
                    <div class="table-wrap">
                        <table class="stack-table" data-gains-total="{{ $key }}">
                            <caption class="visually-hidden">{{ $label }} totals for {{ $year }}</caption>
                            <thead><tr><th scope="col" class="numeric">Pieces</th><th scope="col" class="numeric">Net proceeds</th><th scope="col" class="numeric">Basis</th><th scope="col" class="numeric">Gain or loss (− for a loss)</th></tr></thead>
                            <tbody>
                                <tr class="total-row">
                                    <td class="numeric" data-label="Pieces">{{ number_format($t['pieces']) }}</td>
                                    <td class="numeric" data-label="Net proceeds"><span class="amount">{{ $t['proceeds']->format() }}</span></td>
                                    <td class="numeric" data-label="Basis"><span class="amount">{{ $t['basis']->format() }}</span></td>
                                    <td class="numeric" data-label="Gain or loss"><span class="amount" data-list-total>{{ $t['gain']->formatSigned() }}</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    @if ($rows === [])
                        <p class="muted">No {{ Str::lower($label) }} piece sold in {{ $year }}.</p>
                    @else
                        @include('investments.gains.pieces', ['rows' => $rows, 'capId' => 'g-'.$key.'-cap', 'caption' => $year.' '.Str::lower($label).' pieces', 'refs' => $refs])
                    @endif
                </section>
            @endforeach

            <section class="panel stack" aria-labelledby="g-out">
                <div class="panel-heading"><div><p class="eyebrow">Listed apart</p><h2 id="g-out">Left out of these totals</h2></div></div>
                @if ($leftOut === [])
                    <p class="muted">Nothing sold in {{ $year }} is left out.</p>
                @else
                    <ul class="stack-sm" data-gains-left-out>
                        @foreach ($summary['basis_missing'] as $r)
                            <li>{{ $refs[App\Taxes\PackageData::gainKey($r['piece'])] ?? '' }} <strong>{{ $r['symbol'] }}</strong>, sold {{ Show::shortDay($r['piece']->soldOn) }}, net proceeds {{ $r['piece']->proceeds->format() }}. Basis missing{{ '' }}@can('change-household'): <a href="{{ route('plan.investments.activity.edit', $r['piece']->saleActivityId) }}">enter its basis in Plan › Investments</a> to include it{{ '' }}@endcan.</li>
                        @endforeach
                        @foreach ($summary['tax_advantaged'] as $r)
                            <li>{{ $refs[App\Taxes\PackageData::gainKey($r['piece'])] ?? '' }} <strong>{{ $r['symbol'] }}</strong>, sold {{ Show::shortDay($r['piece']->soldOn) }}, net proceeds {{ $r['piece']->proceeds->format() }}. Tax-advantaged account: in {{ $r['account']->name }}, a tax-advantaged account.</li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <p><a href="{{ route('plan.investments.gains.how') }}">How Keep works out gains</a>, with every rule still to be confirmed.</p>
        @endif
    </div>
@endsection

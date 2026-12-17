@extends('anvil-ui::layouts.app')

{{--
    Taxes › Year › Money in by category (Keep 0.6, plan section J; mockup year, "Money in by
    category, for reference"): every row of money in for the tax year by its category, with
    Spending's arithmetic (transfers and investment cash left out, a split by its lines, a
    refund in a money-in category lowering it), each category's total the figure the Year tab
    links to. For reference: the wage and tax statements are the record.
      year, years, income (IncomeByCategory::year), accounts
--}}

@use('App\Support\Show')
@use('App\Money\Money')

@section('title', 'Money in, '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('taxes.year-pick', ['route' => 'taxes.income', 'id' => 'i-year'])
        <p><a href="{{ route('taxes', ['year' => $year]) }}">Back to the year {{ $year }}</a></p>

        @if ($income['groups'] === [])
            <x-empty-state illustration="no-results" title="No money in for {{ $year }}">
                Money in appears here by its category, with the same arithmetic as Spending.
            </x-empty-state>
        @else
            <p class="lead">Money in for {{ $year }} by category: {{ Show::count($income['count'], 'row') }}, {{ $income['total']->format() }}. The same arithmetic as Spending: transfers and investment cash are left out, and a split counts by its lines. For reference; your wage and tax statements are the record.</p>
            <p class="muted small" data-sign-rule>Amounts are money in as recorded. A refund in a money-in category shows with a minus and lowers its total.</p>

            @foreach ($income['groups'] as $g)
                @php $key = $g['category']?->id ?? 'none'; @endphp
                <section class="panel stack" aria-labelledby="inc-{{ $key }}">
                    <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($g['rows']->count(), 'row') }}</p><h2 id="inc-{{ $key }}">{{ $g['label'] }}</h2></div></div>
                    <div class="table-wrap">
                        <table class="stack-table" data-tax-list="income">
                            <caption class="visually-hidden">Money in for {{ $year }}, {{ $g['label'] }}</caption>
                            <thead><tr><th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col">Account</th><th scope="col" class="numeric">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($g['rows'] as $row)
                                    <tr data-amount-minor="{{ $row->amount_minor }}">
                                        <td data-label="Date"><time datetime="{{ $row->date }}">{{ Show::shortDay($row->date) }}</time></td>
                                        <th scope="row" data-label="Payee"><a href="{{ route('transactions.edit', $row->transaction_id) }}">{{ $row->payee }}</a>@if ($row->line_id !== null)<span class="memo">Split line{{ $row->line_memo !== null ? ': '.$row->line_memo : ' '.$row->line }}</span>@endif</th>
                                        <td data-label="Account">{{ $accounts[$row->account_id] ?? '' }}</td>
                                        <td class="numeric" data-label="Amount"><span class="amount">{{ Money::ofMinor($row->amount_minor)->format() }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><th scope="row">{{ $g['label'] }}</th><td></td><td></td><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $g['total']->format() }}</span></td></tr></tfoot>
                        </table>
                    </div>
                </section>
            @endforeach
        @endif
    </div>
@endsection

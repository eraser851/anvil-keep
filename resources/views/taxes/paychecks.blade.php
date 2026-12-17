@extends('anvil-ui::layouts.app')

{{--
    The paychecks behind withholding (Keep 0.6, plan section C, Z11; mockup payments, "Gross
    pay on the same paychecks"): each transaction with a line tagged for withholding in the
    tax year, its gross pay (the money-in lines of its split) and what its tagged lines
    withheld. The columns add up to the figures on the Payments tab.
      year, years, withholding (PaymentsYear::withholding)
--}}

@use('App\Support\Show')

@section('title', 'Paychecks in '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('taxes.year-pick', ['route' => 'taxes.payments.paychecks', 'id' => 'pc-year'])
        <p><a href="{{ route('taxes.payments', ['year' => $year]) }}">Back to Payments for {{ $year }}</a></p>
        <p class="muted small" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>

        <section class="panel stack" aria-labelledby="pc">
            <div class="panel-heading"><div><p class="eyebrow">{{ Show::count(count($withholding['paychecks']), 'paycheck') }}</p><h2 id="pc">Paychecks with a Withholding tag</h2><p class="muted small">Gross pay is the paycheck's money-in lines as you split it. Your wage statement is the record.</p></div></div>
            @if ($withholding['paychecks'] === [])
                <p>No line with a Withholding tag counts in {{ $year }}.</p>
            @else
                <div class="table-wrap">
                    <table class="stack-table" data-tax-list="paychecks">
                        <caption class="visually-hidden">Paychecks with withholding in {{ $year }}</caption>
                        <thead><tr><th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col">Account</th><th scope="col" class="numeric">Gross pay</th><th scope="col" class="numeric">Withheld</th></tr></thead>
                        <tbody>
                            @foreach ($withholding['paychecks'] as $row)
                                <tr data-amount-minor="{{ $row['gross']->minor() }}">
                                    <td data-label="Date"><time datetime="{{ $row['transaction']->date->format('Y-m-d') }}">{{ Show::shortDay($row['transaction']->date) }}</time></td>
                                    <th scope="row" data-label="Payee"><a href="{{ route('transactions.edit', $row['transaction']) }}">{{ $row['transaction']->payee }}</a></th>
                                    <td data-label="Account">{{ $row['transaction']->account->name }}</td>
                                    <td class="numeric" data-label="Gross pay"><span class="amount">{{ $row['gross']->format() }}</span></td>
                                    <td class="numeric" data-label="Withheld"><span class="amount">{{ $row['withheld']->format() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><th scope="row">Total</th><td></td><td></td><td class="numeric" data-label="Gross pay"><span class="amount" data-list-total>{{ $withholding['gross']->format() }}</span></td><td class="numeric" data-label="Withheld"><span class="amount">{{ $withholding['total']->format() }}</span></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </section>
    </div>
@endsection

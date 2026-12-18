@extends('anvil-ui::layouts.app')

{{--
    Taxes › Year › Medical (Keep 0.6, plan section D; mockup medical): every item tagged with a
    Medical tag in the tax year, each counted once, split by the account that paid it (so money
    from a health savings account shows apart) and by payee, with the total. Keep doesn't say
    what that means for anyone's taxes. A refund lowers its total (Z21). With ?account= the
    list shows one paying account's items, adding up to its figure on the Year tab.
    Each item carries its reference in the package's medical.csv (MED-3).
      year, years, medical (PurposeItems::medical), account, shown, shownTotal, accounts, refs
--}}

@use('App\Support\Show')
@use('App\Money\Money')

@section('title', 'Medical in '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('taxes.year-pick', ['route' => 'taxes.medical', 'id' => 'm-year', 'keep' => $account === null ? [] : ['account' => $account->id]])
        @include('taxes.views', ['current' => 'medical'])

        @if ($medical['items']->isEmpty())
            <x-empty-state illustration="no-results" title="No medical items in {{ $year }}">
                Tag a transaction with a tag for Medical and it is listed here, by the account that paid it.
                <x-slot:actions>
                    <a class="button secondary" href="{{ route('taxes.tags') }}">Tags</a>
                </x-slot:actions>
            </x-empty-state>
        @else
            <p class="lead">Every item tagged with a <em>Medical</em> tag in {{ $year }}: {{ Show::count($medical['items']->count(), 'item') }}, {{ $medical['total']->format() }} spent. Split by the account that paid, so money from the health savings account shows apart. Keep doesn't say what that means for your taxes.</p>
            <p class="muted small" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>

            <div class="grid-2">
                <section class="panel" aria-labelledby="m-acc">
                    <div class="panel-heading"><div><p class="eyebrow">By the account that paid</p><h2 id="m-acc">Accounts</h2></div></div>
                    <div class="table-wrap">
                        <table class="stack-table" data-medical-accounts>
                            <caption class="visually-hidden">Medical in {{ $year }} by the account that paid</caption>
                            <thead><tr><th scope="col">Account</th><th scope="col" class="numeric">Items</th><th scope="col" class="numeric">Total</th></tr></thead>
                            <tbody>
                                @foreach ($medical['by_account'] as $row)
                                    <tr>
                                        <th scope="row"><a href="{{ route('taxes.medical', ['year' => $year, 'account' => $row['account_id']]) }}">{{ $row['name'] }}</a></th>
                                        <td class="numeric" data-label="Items">{{ number_format($row['count']) }}</td>
                                        <td class="numeric" data-label="Total"><span class="amount">{{ $row['total']->format() }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><th scope="row">Total</th><td class="numeric" data-label="Items">{{ number_format($medical['items']->count()) }}</td><td class="numeric" data-label="Total"><span class="amount">{{ $medical['total']->format() }}</span></td></tr></tfoot>
                        </table>
                    </div>
                </section>

                <section class="panel" aria-labelledby="m-pay">
                    <div class="panel-heading"><div><p class="eyebrow">By payee</p><h2 id="m-pay">Payees</h2>
                        @foreach ($medical['refunds'] as $refund)
                            <p class="muted small">The {{ $refund->payee }} total includes a refund of {{ Money::ofMinor($refund->amount_minor)->format() }} on {{ Show::shortDay($refund->date) }}, which lowers it.</p>
                        @endforeach
                    </div></div>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">Medical in {{ $year }} by payee</caption>
                            <thead><tr><th scope="col">Payee</th><th scope="col" class="numeric">Items</th><th scope="col" class="numeric">Total</th></tr></thead>
                            <tbody>
                                @foreach ($medical['by_payee'] as $row)
                                    <tr><th scope="row">{{ $row['payee'] }}</th><td class="numeric" data-label="Items">{{ number_format($row['count']) }}</td><td class="numeric" data-label="Total"><span class="amount">{{ $row['total']->format() }}</span></td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <section class="panel stack" aria-labelledby="m-items">
                <div class="panel-heading"><div>
                    <p class="eyebrow">{{ Show::count($shown->count(), 'item') }}</p>
                    <h2 id="m-items">{{ $account === null ? 'Every medical item' : 'Paid from '.$account->name }}</h2>
                    @if ($account !== null)<p class="muted small"><a href="{{ route('taxes.medical', ['year' => $year]) }}">Every medical item, from every account</a></p>@endif
                    <p class="muted small">The reference names the row of medical.csv in the package.</p>
                </div></div>
                @if ($shown->isEmpty())
                    <p>No medical item in {{ $year }} was paid from {{ $account?->name }}.</p>
                @else
                    <div class="table-wrap">
                        <table class="stack-table" data-tax-list="medical">
                            <caption class="visually-hidden">{{ $account === null ? 'Every item tagged with a Medical tag in '.$year : 'The medical items of '.$year.' paid from '.$account->name }}</caption>
                            <thead><tr><th scope="col">Reference</th><th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col">Account</th><th scope="col">Tagged</th><th scope="col" class="numeric">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($shown as $item)
                                    @include('taxes.item-row', ['item' => $item, 'ref' => $refs[$item->transaction_id.'|'.($item->line_id ?? '-')] ?? ''])
                                @endforeach
                            </tbody>
                            <tfoot><tr class="total-row"><th scope="row">Total</th><td></td><td></td><td></td><td class="numeric" data-label="Items">{{ Show::count($shown->count(), 'item') }}</td><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $shownTotal->format() }}</span></td></tr></tfoot>
                        </table>
                    </div>
                @endif
            </section>
        @endif
    </div>
@endsection

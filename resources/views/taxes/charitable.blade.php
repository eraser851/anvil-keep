@extends('anvil-ui::layouts.app')

{{--
    Taxes › Year › Charitable giving (Keep 0.6, plan section D, Z13; mockup charitable): gifts
    tagged with a Charitable giving tag in the tax year (money given, each counted once, a
    moved one saying so, Z5), gifts not in money typed by hand at the value the person stated
    (Keep values nothing), and both together by recipient. Each table's total is the figure
    the Year tab links to.
      year, years, charitable (PurposeItems::charitable), accounts, canAdd

    Not here yet (the vault, 0.6's step 7): the Document column and the neutral mark "No
    document in the vault"; and each row's reference in the package's charitable.csv (step 9).
--}}

@use('App\Support\Show')
@use('App\Money\Money')
@use('App\Taxes\TagPurpose')

@section('title', 'Charitable giving in '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')
        @include('taxes.year-pick', ['route' => 'taxes.charitable', 'id' => 'c-year'])
        @include('taxes.views', ['current' => 'charitable'])

        <p class="lead">Gifts tagged <em>Charitable giving</em> in {{ $year }}, and gifts not in money that you typed. Money given {{ $charitable['given']->format() }}; not in money {{ $charitable['not_in_money']->format() }}, at the value you stated. Keep doesn't value anything.</p>
        <p class="muted small" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>

        <section class="panel stack" aria-labelledby="c-money" id="c-money-panel">
            <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($charitable['money']->count(), 'gift') }}</p><h2 id="c-money">Money given</h2></div></div>
            @if ($charitable['money']->isEmpty())
                <p>No transaction with a Charitable giving tag counts in {{ $year }}.</p>
            @else
                <div class="table-wrap">
                    <table class="stack-table" data-tax-list="given">
                        <caption class="visually-hidden">Money given in {{ $year }}</caption>
                        <thead><tr><th scope="col" class="col-date">Date</th><th scope="col">Recipient</th><th scope="col">Account</th><th scope="col" class="numeric">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($charitable['money'] as $item)
                                @include('taxes.item-row', ['item' => $item, 'recipient' => true])
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><th scope="row">Money given</th><td></td><td></td><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $charitable['given']->format() }}</span></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </section>

        <section class="panel stack" aria-labelledby="c-goods">
            <div class="panel-heading"><div><p class="eyebrow">Typed by you</p><h2 id="c-goods">Gifts not in money</h2></div></div>
            @if ($charitable['goods']->isEmpty())
                <p>No gift not in money typed for {{ $year }}.</p>
            @else
                <div class="table-wrap">
                    <table class="stack-table" data-tax-list="goods">
                        <caption class="visually-hidden">Gifts not in money in {{ $year }}</caption>
                        <thead><tr><th scope="col" class="col-date">Date</th><th scope="col">Recipient</th><th scope="col">What</th><th scope="col" class="numeric">Value you stated</th></tr></thead>
                        <tbody>
                            @foreach ($charitable['goods'] as $gift)
                                <tr data-amount-minor="{{ $gift->amount_minor }}">
                                    <td data-label="Date"><time datetime="{{ $gift->date->format('Y-m-d') }}">{{ Show::shortDay($gift->date) }}</time></td>
                                    <th scope="row" data-label="Recipient"><a href="{{ route('taxes.gifts.edit', $gift) }}">{{ $gift->recipient }}<span class="visually-hidden">: change this gift</span></a>@if ($gift->tag->purpose !== TagPurpose::Charitable)<span class="memo">Under the tag {{ $gift->tag->name }} ({{ $gift->tag->purpose->label() }})</span>@endif</th>
                                    <td data-label="What">{{ $gift->description }}</td>
                                    <td class="numeric" data-label="Value you stated"><span class="amount">{{ $gift->amount()->format() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><th scope="row">Not in money</th><td></td><td></td><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $charitable['not_in_money']->format() }}</span></td></tr></tfoot>
                    </table>
                </div>
            @endif
            @if ($canAdd)
                <p><a class="button secondary" href="{{ route('taxes.gifts.create', ['year' => $year]) }}">Add a gift not in money</a></p>
            @else
                <p class="muted small">To type a gift not in money, first <a href="{{ route('taxes.tags') }}">make a tag</a> for charitable giving.</p>
            @endif
        </section>

        @if ($charitable['by_recipient'] !== [])
            <section class="panel stack" aria-labelledby="c-rec">
                <div class="panel-heading"><div><p class="eyebrow">Both together</p><h2 id="c-rec">By recipient</h2></div></div>
                <div class="table-wrap">
                    <table class="stack-table" data-tax-list="together">
                        <caption class="visually-hidden">Charitable giving in {{ $year }} by recipient</caption>
                        <thead><tr><th scope="col">Recipient</th><th scope="col" class="numeric">Total</th></tr></thead>
                        <tbody>
                            @foreach ($charitable['by_recipient'] as $row)
                                <tr data-amount-minor="{{ $row['total']->minor() }}"><th scope="row">{{ $row['recipient'] }}</th><td class="numeric" data-label="Total"><span class="amount">{{ $row['total']->format() }}</span></td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr class="total-row"><th scope="row">Together</th><td class="numeric" data-label="Total"><span class="amount" data-list-total>{{ $charitable['together']->format() }}</span></td></tr></tfoot>
                    </table>
                </div>
            </section>
        @endif
    </div>
@endsection

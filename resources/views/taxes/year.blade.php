@extends('anvil-ui::layouts.app')

{{--
    Taxes › Year (Keep 0.6, plan section J; mockups year, year-empty, year-first): each
    tag's items and total in the tax year chosen, by purpose, and the items counted in a
    year other than their date's, with the reason the person gave (Z5). Totals follow the
    sign rule (Z21): what was spent, given, withheld or paid; a refund lowers its total.
    The first time, the starter list is offered here (Z3). The medical, charitable and
    payments sections come with 0.6's step 8.
--}}

@use('App\Support\Show')
@use('App\Taxes\TagPurpose')
@use('App\Money\Money')

@section('title', 'Taxes')
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')

        <form class="filters" method="get" action="{{ route('taxes') }}" novalidate>
            <div class="field">
                <label for="y-year">Tax year</label>
                <select id="y-year" name="year">
                    @foreach ($years as $choice)
                        <option value="{{ $choice }}" @selected($choice === $year)>{{ $choice }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-actions"><button type="submit" class="button secondary">Show</button></div>
        </form>

        @if ($firstUse)
            <p class="lead">Keep gathers what you tag, the payments you record and the documents you add, by tax year, and makes a package for your preparer.</p>
            @include('taxes.starters', ['names' => $starters, 'offered' => true])
        @elseif ($nothing && $movedOut->isEmpty())
            <x-empty-state illustration="no-results" title="Nothing for {{ $year }} yet">
                When a transaction carries a tag, a payment is recorded or a document is added for {{ $year }}, its totals gather here.
                <x-slot:actions>
                    <a class="button primary" href="{{ route('taxes.tags') }}">Choose tags</a>
                </x-slot:actions>
            </x-empty-state>
        @else
            <p class="lead">Everything you recorded for {{ $year }}, by what it is for. Each total links to its list. An item counts in the year of its date unless you moved it.</p>
            <p class="muted" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>

            <section class="panel" aria-labelledby="purpose-title">
                <div class="panel-heading"><div><p class="eyebrow">Tax year {{ $year }}</p><h2 id="purpose-title">Tags by purpose</h2><p class="muted small">A tag counts each item's whole amount. A tagged refund lowers its tag's total.</p></div></div>
                @if ($byPurpose->isEmpty())
                    <p>No tagged item counts in {{ $year }}.</p>
                @else
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">Each tag's items and total in {{ $year }}</caption>
                            <thead><tr><th scope="col">Tag</th><th scope="col">Purpose</th><th scope="col" class="numeric">Items</th><th scope="col" class="numeric">Total</th></tr></thead>
                            <tbody>
                                @foreach (TagPurpose::cases() as $purpose)
                                    @foreach ($byPurpose->get($purpose->value, []) as $row)
                                        <tr>
                                            <td data-label="Tag">{{ $row['tag']->name }}@if ($row['tag']->isRetired()) <span class="meta">Retired</span>@endif</td>
                                            <td data-label="Purpose">{{ $purpose->label() }}</td>
                                            <td data-label="Items" class="numeric">{{ number_format($row['count']) }}</td>
                                            <td data-label="Total" class="numeric"><a class="amount" href="{{ route('taxes.tags.show', [$row['tag'], 'year' => $year]) }}">{{ $row['total']->format() }}<span class="visually-hidden">: the items tagged {{ $row['tag']->name }}</span></a></td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            @if ($movedIn->isNotEmpty() || $movedOut->isNotEmpty())
                <section class="panel stack" aria-labelledby="moved-title">
                    <div class="panel-heading"><div><p class="eyebrow">Tax year {{ $year }}</p><h2 id="moved-title">Counted in a year other than their date's</h2></div></div>
                    @if ($movedIn->isNotEmpty())
                        <h3>Moved into {{ $year }}</h3>
                        <ul class="stack-sm">
                            @foreach ($movedIn as $item)
                                <li><a href="{{ route('transactions.edit', $item->transaction_id) }}">{{ $item->payee }}</a>, {{ Show::shortDay($item->date) }}, {{ Money::ofMinor(-$item->amount_minor)->format() }} ({{ $tagNames[$item->tax_tag_id] ?? '' }}): moved from {{ $item->moved_from }}. <q>{{ $item->moved_reason }}</q></li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($movedOut->isNotEmpty())
                        <h3>Dated in {{ $year }}, counted in another year</h3>
                        <ul class="stack-sm">
                            @foreach ($movedOut as $link)
                                @php $t = $link->transaction ?? $link->line->transaction; @endphp
                                <li><a href="{{ route('transactions.edit', $t) }}">{{ $t->payee }}</a>, {{ Show::shortDay($t->date) }} ({{ $link->tag->name }}): counts in {{ $link->tax_year }}. <q>{{ $link->moved_reason }}</q></li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        @endif
    </div>
@endsection

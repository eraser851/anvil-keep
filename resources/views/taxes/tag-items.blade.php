@extends('anvil-ui::layouts.app')

{{--
    One tag's items in a tax year (Keep 0.6, plan section J; mockups medical and charitable
    for the shape of a list): every item the tag counts in the year chosen, which is the
    year of its date unless the person moved it (Z5), with who set the tag, each row linking
    to its transaction, and the total at the foot, the figure the Year tab shows. Amounts
    follow the sign rule (Z21): what was spent, given, withheld or paid; a refund shows with
    a minus and lowers the total.
      tag, year, years, items (TagTotals::items, this tag), total, accounts, categories,
      rules (by id), lineCounts (lines of each split transaction listed)
--}}

@use('App\Support\Show')
@use('App\Money\Money')
@use('App\Taxes\TagPurpose')

@php
    $verb = match ($tag->purpose) {
        TagPurpose::Medical => 'spent',
        TagPurpose::Charitable => 'given',
        TagPurpose::Withholding => 'withheld',
        TagPurpose::EstimatedPayment => 'paid',
        default => 'in all',
    };
@endphp

@section('title', $tag->name.' in '.$year)
@section('eyebrow', 'Taxes')
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        <form class="filters year-pick" method="get" action="{{ route('taxes.tags.show', $tag) }}" novalidate>
            <div class="field">
                <label for="ti-year">Tax year</label>
                <select id="ti-year" name="year">
                    @foreach ($years as $choice)
                        <option value="{{ $choice }}" @selected($choice === $year)>{{ $choice }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-actions"><button type="submit" class="button secondary">Show</button></div>
        </form>

        <section class="panel stack" aria-labelledby="items-title">
            <div class="panel-heading"><div><p class="eyebrow">Tax year {{ $year }}</p><h2 id="items-title">{{ $tag->name }}</h2></div></div>
            @if ($items->isEmpty())
                <p>Nothing tagged {{ $tag->name }} counts in {{ $year }}.</p>
                <p><a href="{{ route('taxes', ['year' => $year]) }}">Back to {{ $year }}</a></p>
            @else
                <p class="lead">Every item tagged {{ $tag->name }} in {{ $year }}: {{ Show::count($items->count(), 'item') }}, {{ $total->format() }} {{ $verb }}.</p>
                <p class="muted small" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total.</p>
                <div class="table-wrap">
                    <table class="stack-table" data-tag-items>
                        <caption class="visually-hidden">Every item tagged {{ $tag->name }} in {{ $year }}</caption>
                        <thead><tr><th scope="col" class="col-date">Date</th><th scope="col">Payee</th><th scope="col">Account</th><th scope="col">Tagged</th><th scope="col" class="numeric">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($items as $item)
                                @php
                                    $by = match ($item->set_by) {
                                        'rule' => 'by rule'.(isset($rules[$item->rule_id]) ? ' '.$rules[$item->rule_id]->position.', “'.$rules[$item->rule_id]->name.'”' : ''),
                                        'category' => 'by category'.($item->category_id !== null && isset($categories[$item->category_id]) ? ', '.$categories[$item->category_id] : ''),
                                        default => 'by you',
                                    };
                                @endphp
                                <tr data-amount-minor="{{ -$item->amount_minor }}">
                                    <td data-label="Date"><time datetime="{{ $item->date }}">{{ Show::shortDay($item->date) }}</time></td>
                                    <th scope="row" data-label="Payee">
                                        <a class="payee" href="{{ route('transactions.edit', $item->transaction_id) }}">{{ $item->payee }}</a>
                                        @if ($item->line !== null)
                                            <span class="memo">Line {{ $item->line }} of {{ $lineCounts[$item->transaction_id] ?? $item->line }}{{ $item->category !== null && isset($categories[$item->category]) ? ': '.$categories[$item->category] : '' }}{{ $item->line_memo !== null ? ', '.$item->line_memo : '' }}</span>
                                        @endif
                                        @if ($item->moved_from !== null)
                                            <span class="memo">Moved from {{ $item->moved_from }}: “{{ $item->moved_reason }}”</span>
                                        @endif
                                    </th>
                                    <td data-label="Account">{{ $accounts[$item->account_id] ?? '' }}</td>
                                    <td data-label="Tagged">{{ $by }}</td>
                                    <td class="numeric" data-label="Amount"><span class="amount">{{ Money::ofMinor(-$item->amount_minor)->format() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="total-row">
                                <th scope="row">Total</th>
                                <td></td>
                                <td></td>
                                <td class="numeric" data-label="Items">{{ Show::count($items->count(), 'item') }}</td>
                                <td class="numeric" data-label="Total"><span class="amount" data-tag-total>{{ $total->format() }}</span></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>
    </div>
@endsection

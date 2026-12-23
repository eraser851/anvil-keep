@extends('anvil-ui::layouts.app')

{{--
    Taxes › Year (Keep 0.6, plan section J; mockups year, year-empty, year-first): everything
    recorded for the tax year chosen: each tag's total by purpose; medical, by the account that
    paid; charitable giving, money and not in money; payments and withholding, with your target
    and "paid less your target" (a subtraction, never advice, Z12); gains by term, from 0.5;
    money in by category, for reference; and the items counted in a year other than their
    date's, with the reason the person gave (Z5); the year's documents in the vault; and the
    package, with what changed since the last one. Each total links to the list that adds up to
    it. Totals follow the sign rule (Z21): what was spent, given, withheld or paid; a refund
    lowers its total. The first time, the starter list is offered here (Z3).
--}}

@use('App\Support\Show')
@use('App\Taxes\TagPurpose')
@use('App\Money\Money')
@use('Illuminate\Support\Str')

@section('title', 'Taxes')
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @include('taxes.year-pick', ['route' => 'taxes', 'id' => 'y-year'])

        @if ($firstUse)
            <p class="lead">Keep gathers what you tag, the payments you record and the documents you add, by tax year, and makes a package for your preparer.</p>
            @can('change-household')
                @include('taxes.starters', ['names' => $starters, 'offered' => true])
            @endcan
        @elseif ($nothing)
            <x-empty-state illustration="proposals" title="Nothing for {{ $year }} yet">
                When a transaction carries a tag, a payment is recorded or a document is added for {{ $year }}, its totals gather here.
                <x-slot:actions>
                    <a class="button primary" href="{{ route('taxes.tags') }}">{{ Gate::allows('change-household') ? 'Choose tags' : 'The tags' }}</a>
                    @can('change-household')
                    <a class="button secondary" href="{{ route('taxes.documents', ['year' => $year, 'add' => 1]) }}#add">Add a document</a>
                    @endcan
                    <x-change-link class="button secondary" href="{{ route('taxes.payments.create', ['year' => $year]) }}">Record a payment</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            @include('taxes.views', ['current' => 'year'])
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

            <div class="grid-2">
                <section class="panel stack" aria-labelledby="y-med" data-year-section="medical">
                    <div class="panel-heading"><div><p class="eyebrow">Tagged medical</p><h2 id="y-med">Medical</h2></div></div>
                    @if ($medical['items']->isEmpty())
                        <p class="muted">No item with a Medical tag counts in {{ $year }}.</p>
                    @else
                        <dl class="facts facts-figures">
                            <dt>Total, {{ Show::count($medical['items']->count(), 'item') }}</dt>
                            <dd><a class="amount" href="{{ route('taxes.medical', ['year' => $year]) }}" data-total="medical">{{ $medical['total']->format() }}<span class="visually-hidden">: every medical item</span></a></dd>
                            @foreach ($medical['by_account'] as $row)
                                <dt>Paid from {{ $row['name'] }} ({{ number_format($row['count']) }})</dt>
                                <dd><a class="amount" href="{{ route('taxes.medical', ['year' => $year, 'account' => $row['account_id']]) }}" data-total="medical-account">{{ $row['total']->format() }}<span class="visually-hidden">: the medical items paid from {{ $row['name'] }}</span></a></dd>
                            @endforeach
                        </dl>
                        <p><a href="{{ route('taxes.medical', ['year' => $year]) }}">Every medical item</a></p>
                    @endif
                </section>

                <section class="panel stack" aria-labelledby="y-char" data-year-section="charitable">
                    <div class="panel-heading"><div><p class="eyebrow">Tagged charitable</p><h2 id="y-char">Charitable giving</h2></div></div>
                    @if ($charitable['money']->isEmpty() && $charitable['goods']->isEmpty())
                        <p class="muted">No gift counts in {{ $year }}.</p>
                    @else
                        <dl class="facts facts-figures">
                            <dt>Money given, {{ Show::count($charitable['money']->count(), 'gift') }}</dt>
                            <dd><a class="amount" href="{{ route('taxes.charitable', ['year' => $year]) }}#c-money" data-total="given">{{ $charitable['given']->format() }}<span class="visually-hidden">: every gift of money</span></a></dd>
                            <dt>Not in money, the value you stated</dt>
                            <dd><a class="amount" href="{{ route('taxes.charitable', ['year' => $year]) }}#c-goods" data-total="goods">{{ $charitable['not_in_money']->format() }}<span class="visually-hidden">: every gift not in money</span></a></dd>
                            <dt>Together</dt>
                            <dd><a class="amount" href="{{ route('taxes.charitable', ['year' => $year]) }}#c-rec" data-total="together">{{ $charitable['together']->format() }}<span class="visually-hidden">: every gift, by recipient</span></a></dd>
                        </dl>
                        @if ($withoutDocument > 0)
                            <p class="muted small" data-without-document>{{ Show::count($withoutDocument, 'gift has', 'gifts have') }} no document in the vault.</p>
                        @endif
                    @endif
                    <p><a href="{{ route('taxes.charitable', ['year' => $year]) }}">Every gift</a></p>
                </section>

                <section class="panel stack" aria-labelledby="y-pay" data-year-section="payments">
                    <div class="panel-heading"><div><p class="eyebrow">Recorded</p><h2 id="y-pay">Payments and withholding</h2></div></div>
                    @if ($payments === [] && $withholding['items']->isEmpty() && $statements['rows']->isEmpty())
                        <p class="muted">No payment or withholding recorded for {{ $year }}.</p>
                    @else
                        <dl class="facts facts-figures">
                            @foreach ($payments as $p)
                                @php $who = Str::lower($p['paid_to']); @endphp
                                <dt>{{ $p['all_estimated'] ? 'Estimated payments' : 'Payments' }}, {{ $who }} ({{ number_format($p['recorded']) }})</dt>
                                <dd><a class="amount" href="{{ route('taxes.payments', ['year' => $year]) }}#pay-{{ Str::slug($p['paid_to']) }}" data-total="paid">{{ $p['total']->format() }}<span class="visually-hidden">: the payments to {{ $p['paid_to'] }} for {{ $year }}</span></a></dd>
                                @foreach ($p['elsewhere'] as $e)
                                    <dt>Of which paid in {{ $e['when'] }}</dt>
                                    <dd><span class="amount">{{ $e['total']->format() }}</span></dd>
                                @endforeach
                                @if ($p['target'] !== null)
                                    <dt>Your target, {{ $who }}</dt>
                                    <dd><span class="amount">{{ Money::ofMinor($p['target']->amount_minor)->format() }}</span></dd>
                                    <dt>Paid less your target</dt>
                                    <dd><span class="amount">{{ $p['difference']->format() }}</span></dd>
                                @endif
                            @endforeach
                            @foreach ($withholding['by_tag'] as $w)
                                <dt>Withheld, {{ $w['tag']->name }} ({{ number_format($w['count']) }})</dt>
                                <dd><a class="amount" href="{{ route('taxes.tags.show', [$w['tag'], 'year' => $year]) }}" data-total="withheld">{{ $w['total']->format() }}<span class="visually-hidden">: the lines tagged {{ $w['tag']->name }}</span></a></dd>
                            @endforeach
                            @if ($statements['rows']->isNotEmpty())
                                <dt>Typed from a statement, listed apart</dt>
                                <dd><a class="amount" href="{{ route('taxes.payments', ['year' => $year]) }}#p-statement" data-total="statement">{{ $statements['total']->format() }}<span class="visually-hidden">: withholding typed from a statement</span></a></dd>
                            @endif
                        </dl>
                    @endif
                    <p><a href="{{ route('taxes.payments', ['year' => $year]) }}">Payments and withholding</a></p>
                </section>

                <section class="panel stack" aria-labelledby="y-gains" data-year-section="gains">
                    <div class="panel-heading"><div><p class="eyebrow">From your investments</p><h2 id="y-gains">Gains</h2></div></div>
                    @php $leftOut = count($gains['basis_missing']) + count($gains['tax_advantaged']); @endphp
                    @if ($gains['counted'] === [] && $leftOut === 0)
                        <p class="muted">No sales in {{ $year }}.</p>
                    @else
                        <dl class="facts facts-figures">
                            <dt>Short term, {{ Show::count($gains['short']['pieces'], 'piece') }}</dt>
                            <dd><a class="amount" href="{{ route('taxes.gains', ['year' => $year]) }}#g-short" data-total="short">{{ $gains['short']['gain']->formatSigned() }}<span class="visually-hidden">: the short-term pieces</span></a></dd>
                            <dt>Long term, {{ Show::count($gains['long']['pieces'], 'piece') }}</dt>
                            <dd><a class="amount" href="{{ route('taxes.gains', ['year' => $year]) }}#g-long" data-total="long">{{ $gains['long']['gain']->formatSigned() }}<span class="visually-hidden">: the long-term pieces</span></a></dd>
                            @if ($leftOut > 0)
                                <dt>Left out and listed apart</dt>
                                <dd><a href="{{ route('taxes.gains', ['year' => $year]) }}#g-out">{{ Show::count($leftOut, 'piece') }}</a></dd>
                            @endif
                        </dl>
                    @endif
                    <p><a href="{{ route('taxes.gains', ['year' => $year]) }}">Every sale</a></p>
                </section>

                <section class="panel stack" aria-labelledby="y-docs" data-year-section="documents">
                    <div class="panel-heading"><div><p class="eyebrow">In the vault</p><h2 id="y-docs">Documents</h2></div></div>
                    @if ($documents->isEmpty())
                        <p class="muted">No documents for {{ $year }}.</p>
                        <p>@can('change-household')<a href="{{ route('taxes.documents', ['year' => $year, 'add' => 1]) }}#add">Add a document</a>@endcan</p>
                    @else
                        @php $latest = $documents->whereNotNull('received_on')->max('received_on'); @endphp
                        <p>{{ Show::count($documents->count(), 'document') }} for {{ $year }}@if ($latest !== null), the latest received {{ Show::shortDay($latest) }}@endif.</p>
                        <p><a href="{{ route('taxes.documents', ['year' => $year]) }}">The documents</a></p>
                    @endif
                </section>

                <section class="panel stack" aria-labelledby="y-inc" data-year-section="income">
                    <div class="panel-heading"><div><p class="eyebrow">For reference</p><h2 id="y-inc">Money in by category</h2></div></div>
                    @if ($income['groups'] === [])
                        <p class="muted">No money in for {{ $year }}.</p>
                    @else
                        <dl class="facts facts-figures">
                            @foreach ($income['groups'] as $g)
                                <dt>{{ $g['label'] }} ({{ number_format($g['rows']->count()) }})</dt>
                                <dd><a class="amount" href="{{ route('taxes.income', ['year' => $year]) }}#inc-{{ $g['category']?->id ?? 'none' }}" data-total="income-category">{{ $g['total']->format() }}<span class="visually-hidden">: the money in, {{ $g['label'] }}</span></a></dd>
                            @endforeach
                            <dt><strong>Total</strong></dt>
                            <dd><strong><a class="amount" href="{{ route('taxes.income', ['year' => $year]) }}" data-total="income">{{ $income['total']->format() }}<span class="visually-hidden">: all money in</span></a></strong></dd>
                        </dl>
                    @endif
                    <p class="muted small">The same arithmetic as Spending. Your wage and tax statements are the record.</p>
                </section>
            </div>

            @if ($movedIn->isNotEmpty() || $movedOut->isNotEmpty())
                <section class="panel stack" aria-labelledby="moved-title">
                    <div class="panel-heading"><div><p class="eyebrow">Counted in a year other than their date's</p><h2 id="moved-title">{{ $movedIn->isNotEmpty() ? 'Moved into '.$year : 'Moved out of '.$year }}</h2></div></div>
                    @if ($movedIn->isNotEmpty())
                        @if ($movedOut->isNotEmpty())<h3>Moved into {{ $year }}</h3>@endif
                        <ul class="stack-sm">
                            @foreach ($movedIn as $item)
                                <li><strong><a href="{{ route('transactions.edit', $item->transaction_id) }}">{{ $item->payee }}</a>, <time datetime="{{ $item->date }}">{{ Show::shortDay($item->date) }}</time>, {{ Money::ofMinor(-$item->amount_minor)->format() }}</strong> ({{ $tagNames[$item->tax_tag_id] ?? '' }}): moved from {{ $item->moved_from }}. <q>{{ $item->moved_reason }}</q></li>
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

            <section class="panel stack" aria-labelledby="y-package" data-year-section="package">
                <div class="panel-heading"><div><p class="eyebrow">For your preparer</p><h2 id="y-package">The package</h2></div></div>
                @if ($since === null)
                    <p>Not made yet for {{ $year }}. It holds a PDF summary and one CSV per section, every figure with a reference to its rows.</p>
                @elseif ($since['changes'] === [])
                    <p>Made {{ Show::moment($since['package']->made_at) }}. Nothing it lists has changed since.</p>
                @else
                    <p class="notice warning" role="note" data-package-changed>Changed since the package of {{ Show::day($since['package']->made_at) }}: {{ Show::count(count($since['changes']), 'change') }}. <a href="{{ route('taxes.package.changes', ['year' => $year]) }}">What changed</a></p>
                @endif
                <p><a href="{{ route('taxes.package', ['year' => $year]) }}">{{ $since === null ? 'Make the package' : 'Make it again' }}</a></p>
            </section>
        @endif
    </div>
@endsection

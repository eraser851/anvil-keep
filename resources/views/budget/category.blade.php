@extends('anvil-ui::layouts.app')

{{--
    One category's budget (Keep 0.2, plan decision V2; mockup budget-category): this
    month's figures, its rollover switch, month by month since the first budget, and
    this month's transactions in it.
--}}

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', $category->label())
@section('heading', $category->label())

@section('eyebrow')
    <x-crumbs :trail="['Budget' => route('budget'), Month::label($month) => route('budget', ['month' => $month]), $category->name => null]" />
@endsection

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        @if ($line !== null)
            <section class="stat-strip" aria-label="{{ $category->label() }} in {{ Month::name($month) }}">
                <div><p>Budgeted</p><strong class="amount">{{ $line->budgeted->format() }}</strong><small class="stat-note">{{ Month::label($month) }}</small></div>
                <div><p>Carried in</p><strong class="amount">{{ $line->carriedIn->format() }}</strong><small class="stat-note">{{ $line->rollover ? 'Left over from '.Month::name(Month::previous($month)) : 'Rollover is off' }}</small></div>
                <div><p>Spent</p><strong class="amount">{{ $line->spent->format() }}</strong><small class="stat-note">{{ Show::count($transactions->count(), 'transaction') }} in {{ Month::name($month) }}</small></div>
                <div><p>Left</p><strong class="amount">{{ $line->left->format() }}</strong><small class="stat-note">{{ $line->rollover ? 'Carries into '.Month::name(Month::next($month)) : 'Starts fresh next month' }}</small></div>
            </section>
        @else
            <p class="notice info"><strong>No amount in {{ Month::label($month) }}.</strong>@can('change-household') Give it one on <a href="{{ route('budget.setup', ['month' => $month]) }}">the month's setup</a>.@endcan</p>
        @endif

        <section class="panel stack" aria-labelledby="roll-title">
            <h2 id="roll-title">Rollover</h2>
            @cannot('change-household')
                <p>{{ $rollover ? 'On: what is left, or overspent, is carried into next month.' : 'Off: the category starts each month fresh.' }}</p>
            @endcannot
            @can('change-household')
            <form class="stack" method="post" action="{{ route('budget.rollover', $category) }}" novalidate>
                @csrf
                <input type="hidden" name="month" value="{{ $month }}">
                <label class="choice"><input type="checkbox" name="rollover" value="1" @checked($rollover)><span>Carry what is left, or overspent, into next month <span class="help">Off: the category starts each month fresh.@if ($rolloverNames !== []) On for {{ Show::list($rolloverNames) }}.@endif</span></span></label>
                <div class="form-actions"><button type="submit" class="button primary">Save</button></div>
            </form>
            @endcan
        </section>

        @if ($history !== [])
            <section class="panel" aria-labelledby="year-title">
                <div class="panel-heading"><div><p class="eyebrow">{{ $category->label() }}</p><h2 id="year-title">Month by month</h2></div></div>
                <div class="table-wrap">
                    <table class="stack-table quiet-head">
                        <caption class="visually-hidden">{{ $category->label() }}: each month with a budget</caption>
                        <thead><tr><th scope="col">Month</th><th scope="col" class="numeric">Budgeted</th><th scope="col" class="numeric">Carried in</th><th scope="col" class="numeric">Available</th><th scope="col" class="numeric">Spent</th><th scope="col" class="numeric">Carried out</th></tr></thead>
                        <tbody>
                            @foreach ($history as $m => $row)
                                <tr>
                                    <th scope="row" data-label="Month"><a href="{{ route('budget', ['month' => $m]) }}">{{ Month::label($m) }}</a></th>
                                    <td class="numeric" data-label="Budgeted"><span class="amount">{{ $row->budgeted->format() }}</span></td>
                                    <td class="numeric" data-label="Carried in"><span class="amount">{{ $row->carriedIn->format() }}</span></td>
                                    <td class="numeric" data-label="Available"><span class="amount">{{ $row->available->format() }}</span></td>
                                    <td class="numeric" data-label="Spent"><span class="amount">{{ $row->spent->format() }}</span></td>
                                    <td class="numeric" data-label="Carried out">@if ($row->carriedOut()->isNegative())<span class="left-over">Over by {{ $row->carriedOut()->abs()->formatUnsigned() }}</span>@else<span class="amount">{{ $row->carriedOut()->format() }}</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="panel" aria-labelledby="tx-title">
            <div class="panel-heading"><div><p class="eyebrow">{{ Month::name($month) }}</p><h2 id="tx-title">{{ $category->name }} transactions</h2></div><a href="{{ route('spending', ['category' => $category->id, 'month' => $month]) }}">In Spending</a></div>
            @if ($transactions->isEmpty())
                <p class="muted">None in {{ Month::label($month) }}.</p>
            @else
                <ul class="due-list">
                    @foreach ($transactions as $t)
                        @php $amount = $t->splits->isNotEmpty() ? App\Money\Money::sum($t->splits->where('category_id', $category->id)->map(fn ($l) => $l->amount())->all()) : $t->amount(); @endphp
                        <li><span><time datetime="{{ Show::iso($t->date) }}">{{ Show::monthDay($t->date) }}</time> · <a href="{{ route('transactions.edit', $t) }}">{{ $t->payee }}</a>@if ($t->memo !== null) <span class="muted">{{ $t->memo }}</span>@endif @if ($t->splits->isNotEmpty())<span class="meta">Split</span>@endif</span><span class="amount">{{ $amount->formatSigned() }}</span></li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection

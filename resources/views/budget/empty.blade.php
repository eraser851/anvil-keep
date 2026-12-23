@extends('anvil-ui::layouts.app')

{{--
    A month before the first budget (Keep 0.2; mockup budget-empty): the empty state with
    its illustration and "Set up a budget", and what was spent that month.
--}}

@use('App\Support\Month')

@section('title', 'Budget')
@section('eyebrow', 'Budget')
@section('heading', 'Budget')

@section('content')
    @include('partials.budget-tabs')

    <div class="stack-lg">
        @include('partials.status')

        <nav class="month-nav" aria-label="Months">
            <a href="{{ route('budget', ['month' => Month::previous($month)]) }}">‹ {{ Month::name(Month::previous($month)) }}</a>
            <strong>{{ Month::label($month) }}</strong>
            <a href="{{ route('budget', ['month' => Month::next($month)]) }}">{{ Month::name(Month::next($month)) }} ›</a>
        </nav>

        <x-empty-state illustration="budget" title="No budget yet" viewer="Until someone who can change the household sets one up, this page shows what was spent.">
            Set an amount for each kind of spending, and Keep shows what is left as the month goes. Until you do, this page shows what you spent.
            <x-slot:actions>
                <x-change-link class="button primary" href="{{ route('budget.setup', ['month' => $month]) }}">Set up a budget</x-change-link>
            </x-slot:actions>
        </x-empty-state>

        <section class="panel" aria-labelledby="spent-title">
            <div class="panel-heading"><div><p class="eyebrow">{{ Month::label($month) }}</p><h2 id="spent-title">What you spent</h2><p class="muted small">Months before your first budget show what you spent only.</p></div></div>
            @if ($view->actualsOut === [] && $view->needsCategoryOut->isZero())
                <p class="muted">Nothing was spent in {{ Month::label($month) }}.</p>
            @else
                <div class="table-wrap">
                    <table>
                        <caption class="visually-hidden">{{ Month::label($month) }}: money out by category</caption>
                        <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">Spent</th></tr></thead>
                        <tbody>
                            @foreach ($view->actualsOut as $row)
                                @continue($row['spent']->isZero())
                                <tr><td>{{ $row['category']->label() }}</td><td class="numeric"><span class="amount">{{ $row['spent']->format() }}</span></td></tr>
                            @endforeach
                            @unless ($view->needsCategoryOut->isZero())
                                <tr><td><a href="{{ route('spending', ['category' => 'none', 'month' => $month]) }}">Needs a category</a></td><td class="numeric"><span class="amount">{{ $view->needsCategoryOut->format() }}</span></td></tr>
                            @endunless
                        </tbody>
                        <tfoot><tr><td>Total</td><td class="numeric"><span class="amount">{{ $view->totalOut->format() }}</span></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </section>
    </div>
@endsection

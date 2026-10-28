@extends('anvil-ui::layouts.app')

{{--
    The month's budget (Keep 0.2, plan decisions V1 and V2; mockup questions VM1, VM4
    and VM19): one table by group with subtotals, a meter under each category,
    "Carried in" only where rollover is on; "Not budgeted" and "Needs a category"
    below it, and money in expected against received beside them.
--}}

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Budget')
@section('eyebrow', 'Budget')
@section('heading', 'Budget')

@section('actions')
    <a class="button primary" href="{{ route('budget.setup', ['month' => Month::next($month)]) }}">Set up {{ Month::name(Month::next($month)) }}</a>
@endsection

@section('content')
    @php
        $isCurrent = $month === $current;
        $over = $view->over();
        $carried = $view->totalCarriedIn();
    @endphp
    @include('partials.budget-tabs')

    <div class="stack-lg">
        @include('partials.status')

        <nav class="month-nav" aria-label="Months">
            <a href="{{ route('budget', ['month' => Month::previous($month)]) }}">‹ {{ Month::name(Month::previous($month)) }}</a>
            <strong>{{ Month::label($month) }}</strong>
            <a href="{{ route('budget', ['month' => Month::next($month)]) }}">{{ Month::name(Month::next($month)) }} ›</a>
        </nav>

        <section class="stat-strip" aria-label="{{ Month::label($month) }}">
            <div><p>Budgeted</p><strong class="amount">{{ $view->totalBudgeted->format() }}</strong><small>{{ Show::count(count($view->lines), 'category', 'categories') }}</small></div>
            <div><p>Spent</p><strong class="amount">{{ $view->totalSpent->format() }}</strong><small>In budgeted categories{{ $isCurrent ? ', to '.Show::monthDay($today) : '' }}</small></div>
            <div><p>Left</p><strong class="amount">{{ $view->totalLeft->format() }}</strong><small>@if ($carried->isZero()) Nothing carried in @else With {{ $carried->format() }} carried in @endif</small></div>
            <div><p>Over</p><strong>{{ count($over) }}</strong><small>@if ($over === []) None over @else {{ Show::list(array_map(fn ($l) => $l->category->label(), $over)) }} @endif</small></div>
        </section>

        <section class="panel" aria-labelledby="month-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">{{ Month::label($month) }}</p>
                    <h2 id="month-title">Budget and spending by category</h2>
                    <p class="muted small">Spent counts as Spending does: transfers left out, a refund lowering its category, a split line in its own category.</p>
                </div>
                <a href="{{ route('budget.setup', ['month' => $month]) }}">Edit amounts</a>
            </div>
            <div class="table-wrap">
                <table class="budget-table stack-table">
                    <caption class="visually-hidden">{{ Month::label($month) }}: budgeted, carried in, spent and left by category</caption>
                    <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">Budgeted</th><th scope="col" class="numeric">Carried in</th><th scope="col" class="numeric">Spent</th><th scope="col" class="numeric">Left</th></tr></thead>
                    @foreach ($view->groups() as $group)
                        <tbody>
                            <tr class="group-row"><th scope="rowgroup" colspan="5">{{ $group['name'] }}</th></tr>
                            @foreach ($group['lines'] as $line)
                                <tr>
                                    <td class="cat-cell"><a href="{{ route('budget.category', [$line->category, 'month' => $month]) }}">{{ $line->category->name }}</a>@if ($line->rollover) <span class="badge">Rolls over</span>@endif<x-meter :spent="$line->spent" :available="$line->available" /></td>
                                    <td class="numeric" data-label="Budgeted"><span class="amount">{{ $line->budgeted->format() }}</span></td>
                                    <td class="numeric" data-label="Carried in">@if ($line->rollover)<span class="amount">{{ $line->carriedIn->format() }}</span>@else<span class="muted">—</span>@endif</td>
                                    <td class="numeric" data-label="Spent"><span class="amount">{{ $line->spent->format() }}</span></td>
                                    <td class="numeric" data-label="Left">@if ($line->isOver())<span class="left-over">Over by {{ $line->left->abs()->formatUnsigned() }}</span>@else<span class="amount">{{ $line->left->format() }}</span>@endif</td>
                                </tr>
                            @endforeach
                            <tr class="subtotal">
                                <td data-label="Subtotal">{{ $group['name'] }} subtotal</td>
                                <td class="numeric" data-label="Budgeted"><span class="amount">{{ $group['budgeted']->format() }}</span></td>
                                <td class="numeric" data-label="Carried in">@if ($group['carriedIn']->isZero())<span class="muted">—</span>@else<span class="amount">{{ $group['carriedIn']->format() }}</span>@endif</td>
                                <td class="numeric" data-label="Spent"><span class="amount">{{ $group['spent']->format() }}</span></td>
                                <td class="numeric" data-label="Left">@if ($group['left']->isNegative())<span class="left-over">Over by {{ $group['left']->abs()->formatUnsigned() }}</span>@else<span class="amount">{{ $group['left']->format() }}</span>@endif</td>
                            </tr>
                        </tbody>
                    @endforeach
                    <tfoot>
                        <tr>
                            <td>Total</td>
                            <td class="numeric" data-label="Budgeted"><span class="amount">{{ $view->totalBudgeted->format() }}</span></td>
                            <td class="numeric" data-label="Carried in"><span class="amount">{{ $carried->format() }}</span></td>
                            <td class="numeric" data-label="Spent"><span class="amount">{{ $view->totalSpent->format() }}</span></td>
                            <td class="numeric" data-label="Left">@if ($view->totalLeft->isNegative())<span class="left-over">Over by {{ $view->totalLeft->abs()->formatUnsigned() }}</span>@else<span class="amount">{{ $view->totalLeft->format() }}</span>@endif</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>

        <div class="grid-2">
            <section class="panel" aria-labelledby="notb-title">
                <div class="panel-heading"><div><p class="eyebrow">Not budgeted</p><h2 id="notb-title">Spending with no amount</h2></div></div>
                @if ($view->notBudgeted === [])
                    <p class="muted">Nothing in {{ Month::name($month) }}{{ $isCurrent ? ' so far' : '' }}. A category with spending and no amount shows here.</p>
                @else
                    <ul class="due-list">
                        @foreach ($view->notBudgeted as $row)
                            <li><span><a href="{{ route('spending', ['category' => $row['category']->id, 'month' => $month]) }}">{{ $row['category']->label() }}</a></span><span class="amount">{{ $row['spent']->format() }}</span></li>
                        @endforeach
                    </ul>
                @endif
                @if ($view->needsCategoryCount > 0)
                    <p><a href="{{ route('spending', ['category' => 'none', 'month' => $month]) }}">Needs a category</a>: <span class="amount">{{ $view->needsCategoryOut->format() }}</span> in {{ Show::count($view->needsCategoryCount, 'transaction') }}, not counted in any category until sorted.</p>
                @endif
            </section>

            <section class="panel" aria-labelledby="in-title">
                <div class="panel-heading"><div><p class="eyebrow">Money in</p><h2 id="in-title">Expected and received</h2></div></div>
                @if ($moneyIn !== [])
                    <dl class="facts">
                        @foreach ($moneyIn as $row)
                            <dt>{{ $row['label'] }}</dt><dd><span class="amount">{{ $row['amount']->format() }}</span>@if ($row['note'] !== null) <span class="muted">({{ $row['note'] }})</span>@endif</dd>
                        @endforeach
                    </dl>
                @else
                    <p class="muted">Nothing has come in yet this month.</p>
                @endif
                @if ($view->income === [])
                    <p class="muted small">Add what you expect to come in on <a href="{{ route('budget.setup', ['month' => $month]) }}">the month's setup</a>.</p>
                @endif
            </section>
        </div>
    </div>
@endsection

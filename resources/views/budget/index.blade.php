@extends('anvil-ui::layouts.app')

{{--
    The month's budget (Keep 0.2, plan decisions V1 and V2; mockup questions VM1, VM4
    and VM19): "Not budgeted" and "Needs a category" below the categories, and money in
    expected against received beside them. Keep 0.3 (the design critique; mockup budget,
    WM21 and WM22; plan G): each group a disclosure, open by default, that folds to its
    line with Available, Spent and Left (no script needed); each category's bar with a
    "today" mark in the current month, amber near the limit (90% or more spent), red
    over, each said in words too; and on a phone each category in two lines.
--}}

@use('App\Support\Month')
@use('App\Support\Show')

@section('title', 'Budget')
@section('eyebrow', 'Budget')
@section('heading', 'Budget')

@section('actions')
    <x-change-link class="button primary" href="{{ route('budget.setup', ['month' => Month::next($month)]) }}">Set up {{ Month::name(Month::next($month)) }}</x-change-link>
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
            <div><p>Budgeted</p><strong class="amount">{{ $view->totalBudgeted->format() }}</strong><small class="stat-note">{{ Show::count(count($view->lines), 'category', 'categories') }}</small></div>
            <div><p>Spent</p><strong class="amount">{{ $view->totalSpent->format() }}</strong><small class="stat-note">In budgeted categories{{ $isCurrent ? ', to '.Show::monthDay($today) : '' }}</small></div>
            <div><p>Left</p><strong class="amount">{{ $view->totalLeft->format() }}</strong><small class="stat-note">@if ($carried->isZero()) Nothing carried in @else With {{ $carried->format() }} carried in @endif</small></div>
            <div><p>Over</p><strong>{{ count($over) }}</strong><small class="stat-note">@if ($over === []) None over @else {{ Show::list(array_map(fn ($l) => $l->category->label(), $over)) }} @endif</small></div>
        </section>

        @php
            // Keep 0.3 (the design critique; WM21, WM22): today's place in the month, on the current month only.
            $pace = $isCurrent ? App\Support\Meter::pace($today) : null;
        @endphp
        <section class="panel stack" aria-labelledby="month-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">{{ Month::label($month) }}</p>
                    <h2 id="month-title">Budget and spending by category</h2>
                    <p class="muted small">Spent counts as Spending does: transfers left out, a refund lowering its category, a split line in its own category. Each group folds to its line when you choose its name.@if ($pace !== null) The mark across each bar is today: {{ $today->format('j') }} of {{ Month::name($month) }}'s {{ $today->format('t') }} days have gone.@endif</p>
                </div>
                <x-change-link href="{{ route('budget.setup', ['month' => $month]) }}">Edit amounts</x-change-link>
            </div>
            <p class="pace-key">@if ($pace !== null)<span><span class="key-today"></span>Today, {{ Show::monthDay($today) }} ({{ intdiv((int) str_replace('.', '', $pace) + 5, 10) }}% of the month)</span>@endif<span><span class="key-near"></span>Near the limit: 90% or more spent</span><span><span class="key-over"></span>Over</span></p>
            <div class="budget-head" aria-hidden="true"><span>Group and category</span><span>Available</span><span>Spent</span><span>Left</span></div>
            <div class="budget-groups">
                @foreach ($view->groups() as $group)
                    <details class="budget-group" open>
                        <summary><span class="g-name">{{ $group['name'] }}</span> <span class="g-fig g-available"><small>Available</small> <span class="amount">{{ $group['available']->format() }}</span></span> <span class="g-fig g-spent"><small>Spent</small> <span class="amount">{{ $group['spent']->format() }}</span></span> <span class="g-fig"><small>Left</small> @if ($group['left']->isNegative())<span class="left-over">Over by {{ $group['left']->abs()->formatUnsigned() }}</span>@else<span class="amount">{{ $group['left']->format() }}</span>@endif</span></summary>
                        <div class="table-wrap">
                            <table class="budget-rows">
                                <colgroup><col><col class="col-fig"><col class="col-fig"><col class="col-fig"></colgroup>
                                <caption class="visually-hidden">{{ $group['name'] }}: available, spent and left by category, {{ Month::label($month) }}</caption>
                                <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">Available</th><th scope="col" class="numeric">Spent</th><th scope="col" class="numeric">Left</th></tr></thead>
                                <tbody>
                                    @foreach ($group['lines'] as $line)
                                        @php
                                            $isOver = $line->isOver();
                                            $isNear = App\Support\Meter::near($line->spent, $line->available);
                                        @endphp
                                        <tr>
                                            <td class="c-cat">
                                                <span class="cat-name"><a href="{{ route('budget.category', [$line->category, 'month' => $month]) }}">{{ $line->category->name }}</a>@if ($line->rollover) <span class="status chip accent">Rolls over</span>@endif</span>
                                                <span class="cat-bar">
                                                    <svg @class(['pace', 'near' => $isNear, 'over' => $isOver]) viewBox="0 0 100 14" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="meter-track" y="4" width="100" height="6"></rect><rect class="meter-fill" y="4" width="{{ App\Support\Meter::width($line->spent, $line->available) }}" height="6"></rect>@if ($pace !== null)<line class="today" x1="{{ $pace }}" x2="{{ $pace }}" y1="0" y2="14" vector-effect="non-scaling-stroke"></line>@endif</svg>
                                                    <span class="cat-line">{{ $line->spent->format() }} of {{ $line->available->format() }}@if ($line->rollover && ! $line->carriedIn->isZero()), {{ $line->carriedIn->format() }} carried in @endif</span>
                                                </span>
                                            </td>
                                            <td class="numeric c-available"><span class="amount">{{ $line->available->format() }}</span></td>
                                            <td class="numeric c-spent"><span class="amount">{{ $line->spent->format() }}</span></td>
                                            <td class="numeric c-left">@if ($isOver)<span class="left-over">Over by {{ $line->left->abs()->formatUnsigned() }}</span>@elseif ($isNear)<span class="near-limit">{{ $line->left->format() }} left</span>@else<span class="amount">{{ $line->left->format() }}</span>@endif</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endforeach
            </div>
            <p class="muted small">Total: {{ $view->totalAvailable->format() }} available, {{ $view->totalSpent->format() }} spent, {{ $view->totalLeft->isNegative() ? 'over by '.$view->totalLeft->abs()->formatUnsigned() : $view->totalLeft->format().' left' }}{{ $carried->isZero() ? '' : ', with '.$carried->format().' carried in' }}.</p>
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
                    @can('change-household')<p class="muted small">Add what you expect to come in on <x-change-link href="{{ route('budget.setup', ['month' => $month]) }}">the month's setup</x-change-link>.</p>@endcan
                @endif
            </section>
        </div>
    </div>
@endsection

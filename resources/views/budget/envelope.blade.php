@extends('anvil-ui::layouts.app')

{{--
    The month in envelope mode (Keep 0.2, plan decision V3; mockup question VM3):
    "To assign", an overspent category in red until money is moved to cover it, the
    move form, every category's carried in, assigned, moved, spent and available,
    and the year's moves as they are kept in the history.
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
    @include('partials.budget-tabs')

    <div class="stack-lg">
        @include('partials.status')

        <div class="notice info" role="status"><strong>Envelope mode is on for the household.</strong><p>Every category rolls over. Spend only what a category holds{{ Gate::allows('change-household') ? '; move money between categories when you need to' : '' }}.</p></div>

        <nav class="month-nav" aria-label="Months">
            <a href="{{ route('budget', ['month' => Month::previous($month)]) }}">‹ {{ Month::name(Month::previous($month)) }}</a>
            <strong>{{ Month::label($month) }}</strong>
            <a href="{{ route('budget', ['month' => Month::next($month)]) }}">{{ Month::name(Month::next($month)) }} ›</a>
        </nav>

        <section class="panel stack" aria-labelledby="assign-title">
            <h2 id="assign-title">To assign</h2>
            <div class="to-assign"><strong class="amount">{{ $envelope->toAssign->format() }}</strong><span class="muted">{{ $envelope->moneyIn->format() }} came in this month, plus {{ $envelope->toAssignCarriedIn->format() }} not assigned in {{ Month::name(Month::previous($month)) }}{{ $envelope->returned->isZero() ? '' : ', plus '.$envelope->returned->format().' from a category that was retired' }}, less {{ $envelope->assigned->format() }} assigned.</span></div>
            @unless ($envelope->needsCategoryIn->isZero())
                <p class="muted small">Money in that needs a category ({{ $envelope->needsCategoryIn->format() }}) is not counted until it has one.</p>
            @endunless
        </section>

        <section class="panel stack" aria-labelledby="move-title">
            @if ($over !== null)
                <div class="notice danger" role="status"><strong>{{ $over['category']->label() }} is overspent by {{ $over['available']->abs()->formatUnsigned() }}.</strong><p>It stays red until money is moved to cover it.</p></div>
            @endif
            <h2 id="move-title">{{ Gate::allows('change-household') ? 'Move money between categories' : 'Moving money' }}</h2>
            @cannot('change-household')
                <p>Money can be moved between categories by someone who can change the household. The “Moved” column says how much was.</p>
            @endcannot
            @can('change-household')
            <form class="move-form" method="post" action="{{ route('budget.moves.store') }}" novalidate>
                @csrf
                <input type="hidden" name="month" value="{{ $month }}">
                @php
                    $from = old('from', $moveFrom?->id ?? 'assign');
                    $to = old('to', $over['category']->id ?? null);
                    $holds = collect($envelope->lines)->keyBy(fn ($l) => $l['category']->id);
                @endphp
                <div class="field">
                    <label for="mv-from">From</label>
                    <select id="mv-from" name="from" aria-describedby="mv-from-help">
                        <option value="assign" @selected((string) $from === 'assign')>To assign ({{ $envelope->toAssign->format() }})</option>
                        @include('partials.category-options', ['categories' => $categories, 'selected' => is_numeric($from) ? (int) $from : null, 'current' => null])
                    </select>
                    <p class="help" id="mv-from-help">@if ($moveFrom !== null){{ $moveFrom->name }} holds {{ ($holds[$moveFrom->id]['available'] ?? null)?->format() }}.@else The money still to assign, or a category's.@endif</p>
                </div>
                <div class="field">
                    <label for="mv-to">To</label>
                    <select id="mv-to" name="to" aria-describedby="mv-to-help">
                        @include('partials.category-options', ['categories' => $categories, 'selected' => $to, 'current' => null])
                    </select>
                    <p class="help" id="mv-to-help">@if ($over !== null){{ $over['category']->name }} holds {{ $over['available']->format() }}.@else The category that gets the money.@endif</p>
                </div>
                <div class="field">
                    <label for="mv-amount">Amount</label>
                    <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="mv-amount" name="amount" type="text" inputmode="decimal" value="{{ old('amount', $over === null ? '' : $over['available']->abs()->toPlainString()) }}" placeholder="0.00" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="mv-amount-error" @enderror></div>
                    @error('amount')<p class="error" id="mv-amount-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label for="mv-memo">Memo <span class="muted">(optional)</span></label>
                    <input id="mv-memo" name="memo" type="text" value="{{ old('memo') }}" autocomplete="off" maxlength="500">
                </div>
                <div class="form-actions"><button type="submit" class="button primary">{{ $over === null ? 'Move the money' : 'Move '.$over['available']->abs()->formatUnsigned() }}</button></div>
            </form>
            @endcan
        </section>

        <section class="panel" aria-labelledby="env-title">
            <div class="panel-heading"><div><p class="eyebrow">{{ Month::label($month) }}</p><h2 id="env-title">Categories</h2></div><x-change-link href="{{ route('budget.setup', ['month' => $month]) }}">Edit amounts</x-change-link></div>
            <div class="table-wrap">
                <table class="budget-table stack-table">
                    <caption class="visually-hidden">{{ Month::label($month) }} in envelope mode: carried in, assigned, moved, spent and available</caption>
                    <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">Carried in</th><th scope="col" class="numeric">Assigned</th><th scope="col" class="numeric">Moved</th><th scope="col" class="numeric">Spent</th><th scope="col" class="numeric">Available</th></tr></thead>
                    @foreach (collect($envelope->lines)->groupBy(fn ($l) => $l['category']->group->name) as $group => $lines)
                        <tbody>
                            <tr class="group-row"><th scope="rowgroup" colspan="6">{{ $group }}</th></tr>
                            @foreach ($lines as $line)
                                <tr>
                                    <td class="cat-cell">{{ $line['category']->name }}<x-meter :spent="$line['spent']" :available="$line['carriedIn']->plus($line['assigned'])->plus($line['moved'])" /></td>
                                    <td class="numeric" data-label="Carried in"><span class="amount">{{ $line['carriedIn']->format() }}</span></td>
                                    <td class="numeric" data-label="Assigned"><span class="amount">{{ $line['assigned']->format() }}</span></td>
                                    <td class="numeric" data-label="Moved">@if ($line['moved']->isZero())<span class="muted">—</span>@else<span class="amount">{{ $line['moved']->formatSigned() }}</span>@endif</td>
                                    <td class="numeric" data-label="Spent"><span class="amount">{{ $line['spent']->format() }}</span></td>
                                    <td class="numeric" data-label="Available">@if ($line['available']->isNegative())<span class="left-over">{{ $line['available']->format() }}</span>@else<span class="amount">{{ $line['available']->format() }}</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
        </section>

        <section class="panel" aria-labelledby="moves-title">
            <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="moves-title">Moves this year</h2></div></div>
            @if ($yearMoves->isEmpty())
                <p class="muted">No money was moved between categories in {{ substr($month, 0, 4) }}.</p>
            @else
                @php $people = App\Models\User::query()->whereIn('id', $yearMoves->pluck('user_id')->filter()->unique())->pluck('name', 'id'); @endphp
                <ol class="history">
                    @foreach ($yearMoves as $move)
                        <li>
                            <p class="when"><time datetime="{{ Show::iso($move->date) }}">{{ Show::shortDay($move->date) }}</time>@if ($move->user_id !== null && isset($people[$move->user_id])) · {{ $people[$move->user_id] }}@endif</p>
                            <p>Moved {{ $move->amount()->format() }} from {{ $move->from?->label() }} to {{ $move->to->label() }}@if ($move->memo !== null): <q>{{ $move->memo }}</q>@endif.</p>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
@endsection

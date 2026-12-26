@extends('anvil-ui::layouts.app')

{{--
    One goal (Keep 0.4, plan section A; mockups XM4 to XM8): where its money is, its
    figures and how each is worked out, saved at each month end as a chart with its
    sentence and table, and its entries. Over-earmarked, a date passed and reached each
    say so; "Mark as reached" is offered and never set by Keep. Arithmetic only.
--}}

@use('App\Models\Goal')
@use('App\Support\Month')
@use('App\Support\Show')

@section('title', $goal->name)
@section('eyebrow', 'Plan')
@section('heading', $goal->name)

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($earmarks !== null && $earmarks['short']->isPositive())
            <div class="notice warning" role="status">
                <strong>{{ $goal->account->name }} holds {{ $earmarks['short']->format() }} less than its earmarks.</strong>
                It holds {{ $earmarks['balance']->format() }}; its earmarks add up to {{ $earmarks['earmarks']->format() }}: {{ Show::list(array_map(fn ($p) => $p['goal']->name.' '.$p['amount']->format(), $earmarks['per'])) }}. Keep doesn't move or cut any earmark.
                <div class="cluster">@can('change-household')<a href="#entries">Take some back</a> @endcan<a href="{{ route('accounts.show', $goal->account) }}">See {{ $goal->account->name }}</a></div>
            </div>
        @endif

        @if ($goal->account?->isArchived())
            <div class="notice warning" role="status"><strong>{{ $goal->account->name }} is archived.</strong> The goal still shows what it holds; nothing new comes into an archived account. <x-change-link href="{{ route('goals.edit', $goal) }}">Change where its money is</x-change-link></div>
        @endif

        @if ($figures->reachedOffered && $goal->status === Goal::ACTIVE)
            <div class="notice success" role="status">
                <strong>{{ $figures->saved->format() }} of {{ $figures->target->format() }}: the target is reached.</strong>
                {{ Gate::allows('change-household') ? 'Mark the goal as reached when you\'re ready; ' : '' }}Keep never marks it for you.@if ($goal->isEarmark()) The earmark stays in {{ $goal->account->name }} until you take it back.@endif
                @can('change-household')
                <form class="skip-form" method="post" action="{{ route('goals.status', $goal) }}">@csrf<input type="hidden" name="status" value="reached"><button type="submit" class="button primary">Mark as reached</button></form>
                @endcan
            </div>
        @elseif ($figures->datePassed && $figures->left !== null && $figures->left->isPositive())
            <div class="notice info" role="status"><strong>The date has passed.</strong> {{ $figures->left->format() }} is still to save. The target date was {{ Show::day($goal->target_date) }}. <x-change-link href="{{ route('goals.edit', $goal) }}">Change the date</x-change-link></div>
        @endif

        @if ($goal->status !== Goal::ACTIVE)
            <p class="muted">{{ $goal->status === Goal::REACHED ? 'Marked as reached.' : 'Archived: it is not listed with the goals in use.' }}</p>
        @endif

        <p class="lead">{{ $goal->isByHand() ? 'Recorded by hand: Keep can\'t check it against a balance' : $goal->moneyLabel() }}, started {{ Show::shortDay($goal->starts_on) }}@if ($goal->is_emergency), the emergency fund @endif</p>

        <dl class="figure-row">
            <div><dt>Saved</dt><dd>{{ $figures->saved->format() }}<small>@if ($figures->target !== null){{ $figures->percent }}% of {{ $figures->target->format() }}@else No target @endif</small></dd></div>
            @if ($figures->left !== null)
                <div><dt>Left</dt><dd>{{ $figures->left->format() }}<small>@if ($goal->target_date !== null)By {{ Show::shortDay($goal->target_date) }}@else No target date @endif</small></dd></div>
            @endif
            @if ($figures->needed !== null && ! $figures->reachedOffered)
                <div><dt>A month needed</dt><dd>{{ $figures->needed->format() }}<small>{{ Show::count($figures->monthsLeft, 'month') }}, rounded up to the cent</small></dd></div>
            @elseif ($figures->datePassed && $figures->left !== null && $figures->left->isPositive())
                <div><dt>Still to save</dt><dd>{{ $figures->left->format() }}<small>The date has passed</small></dd></div>
            @endif
            @unless ($goal->is_emergency || $figures->reachedOffered)
                <div><dt>Last 3 months</dt><dd>{{ $figures->noProgress() && $figures->pace->isZero() ? '$0.00' : $figures->pace->formatSigned() }}<small>@if ($figures->noProgress())No progress in the last 3 months @else A month on average{{ '' }}@if ($figures->aboutMonths !== null); about {{ Show::count($figures->aboutMonths, 'month') }} at this pace @endif @endif</small></dd></div>
            @endunless
        </dl>

        <p class="how">
            @if ($figures->needed !== null && ! $figures->reachedOffered)
                A month needed = what is left, {{ $figures->left->format() }}, ÷ the months from {{ Month::name(Month::next(Month::of($today))) }} to the target's month, both counted ({{ $figures->monthsLeft }}), rounded up to the cent so paying it reaches the target.
            @endif
            @unless ($goal->is_emergency)
                The last 3 months = the change from {{ Show::shortDay(Month::last(Month::previous($figures->paceMonths[0]))) }} ({{ $figures->paceFrom->format() }}) to {{ Show::shortDay(Month::last($figures->paceMonths[2])) }} ({{ $figures->paceTo->format() }}) ÷ 3, half up.
            @else
                The emergency fund shows no pace: a whole account's change includes its interest. The gauge says how many months of essentials it covers.
            @endunless
        </p>

        <section class="panel" aria-labelledby="goal-chart-title">
            <div class="panel-heading"><div><h2 id="goal-chart-title">Saved over time</h2></div></div>
            @include('plan.chart', [
                'chart' => $chart,
                'id' => 'goal',
                'legend' => array_values(array_filter([['line', 'Saved at each month end'], $figures->target !== null ? ['dashed', 'The target, '.$figures->target->format()] : null])),
                'caption' => 'Each point is what the goal held at a month end, and today.',
                'table' => 'goal-table',
            ])
        </section>

        <section class="panel" aria-labelledby="goal-table">
            <div class="panel-heading"><div><h2 id="goal-table">Saved at each month end</h2></div></div>
            <div class="table-wrap">
                <table class="report-table stack-table">
                    <caption class="visually-hidden">{{ $goal->name }}: saved at each month end</caption>
                    <thead><tr><th scope="col">Date</th><th scope="col" class="numeric">Saved</th>@if ($figures->target !== null)<th scope="col" class="numeric">Of the target</th>@endif @if ($goal->isEarmark())<th scope="col">{{ $goal->account->name }}</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($figures->series as $s)
                            <tr>
                                <th scope="row">{{ Show::shortDay($s['date']) }}@if ($s['today']) (today)@endif</th>
                                <td class="numeric main-amount" data-label="Saved"><span class="amount">{{ $s['saved']->format() }}</span></td>
                                @if ($figures->target !== null)<td class="numeric" data-label="Of the target">{{ $figures->percentOf($s['saved']) }}%</td>@endif
                                @if ($goal->isEarmark())
                                    <td data-label="{{ $goal->account->name }}">@if ($s['short'] !== null)<span class="below-line">Held {{ $s['short']->format() }} less than its earmarks</span>@else<span class="muted">Covered</span>@endif</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        @unless ($goal->isWhole())
            <section class="panel stack" aria-labelledby="entries">
                <div class="panel-heading"><div><h2 id="entries">Entries</h2><p class="muted small">Plus sets money aside, minus takes it back.@if ($goal->isEarmark()) An entry can name the transfer that moved the money.@endif</p></div></div>
                <div class="table-wrap">
                    <table class="txn-table stack-table">
                        <caption class="visually-hidden">{{ $goal->name }}: each entry</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Memo</th><th scope="col">Where it came from</th><th scope="col" class="numeric">Amount</th><th scope="col"><span class="visually-hidden">Remove</span></th></tr></thead>
                        <tbody>
                            @forelse ($entries as $entry)
                                <tr>
                                    <td data-label="Date"><time datetime="{{ Show::iso($entry->date) }}">{{ Show::shortDay($entry->date) }}</time></td>
                                    <td data-label="Memo">{{ $entry->memo ?? '' }}</td>
                                    <td data-label="Where it came from">@if ($entry->transaction !== null)<a href="{{ route('transactions.edit', $entry->transaction) }}">Transfer {{ $entry->transaction->amount_minor > 0 ? 'from' : 'to' }} {{ $entry->transaction->peer?->account?->name ?? 'another account' }}, {{ Show::monthDay($entry->transaction->date) }}</a>@else<span class="muted">Typed by you</span>@endif</td>
                                    <td class="numeric main-amount" data-label="Amount"><span class="amount">{{ $entry->amount()->formatSigned() }}</span></td>
                                    <td>@can('change-household')<form class="skip-form" method="post" action="{{ route('goals.entries.destroy', [$goal, $entry]) }}">@csrf @method('DELETE')<button type="submit" class="button secondary">Remove<span class="visually-hidden"> the entry of {{ $entry->amount()->formatSigned() }} on {{ Show::shortDay($entry->date) }}</span></button></form>@endcan</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="muted">No entries yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @can('change-household')
                <form class="stack" method="post" action="{{ route('goals.entries.store', $goal) }}" novalidate>
                    @csrf
                    <h3>Add an entry</h3>
                    <div class="form-grid">
                        <x-anvil-ui::field name="date" label="Date" type="date" :value="old('date', $today)" required />
                        <div class="field">
                            <label for="e-amount">Amount</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="e-amount" name="amount" type="text" inputmode="decimal" value="{{ old('amount') }}" placeholder="0.00" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="e-amount-error" @enderror></div>
                            @error('amount')<p class="error" id="e-amount-error">{{ $message }}</p>@enderror
                        </div>
                        <fieldset class="inline-choices">
                            <legend>Which way</legend>
                            <label class="choice"><input type="radio" name="direction" value="in" @checked(old('direction', 'in') === 'in')><span>Set aside</span></label>
                            <label class="choice"><input type="radio" name="direction" value="out" @checked(old('direction') === 'out')><span>Take back</span></label>
                        </fieldset>
                    </div>
                    <x-anvil-ui::field name="memo" label="Memo" :optional="true" :value="old('memo')" maxlength="255" autocomplete="off" />
                    @if ($goal->isEarmark() && $transfers->isNotEmpty())
                        <div class="field">
                            <label for="e-transfer">The transfer that moved it <span class="muted">(optional)</span></label>
                            <select id="e-transfer" name="transfer">
                                <option value="">None</option>
                                @foreach ($transfers as $t)
                                    <option value="{{ $t->id }}" @selected((string) old('transfer') === (string) $t->id)>{{ App\Http\Controllers\GoalController::transferLabel($t) }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="form-actions"><button type="submit" class="button primary">Add the entry</button></div>
                </form>
                @endcan
            </section>
        @endunless

        @can('change-household')
        <section class="panel stack" aria-labelledby="more-title">
            <h2 id="more-title">Other changes</h2>
            <div class="form-actions">
                <x-change-link class="button secondary" href="{{ route('goals.edit', $goal) }}">Change the goal</x-change-link>
                @if ($goal->status !== Goal::ACTIVE)
                    @can('change-household')
                    <form method="post" action="{{ route('goals.status', $goal) }}">@csrf<input type="hidden" name="status" value="active"><button type="submit" class="button secondary">Make it active again</button></form>
                    @endcan
                @endif
                @if ($goal->status !== Goal::ARCHIVED)
                    @can('change-household')
                    <form method="post" action="{{ route('goals.status', $goal) }}">@csrf<input type="hidden" name="status" value="archived"><button type="submit" class="button secondary">Archive it</button></form>
                    @endcan
                @endif
                <form method="post" action="{{ route('goals.destroy', $goal) }}">@csrf @method('DELETE')<button type="submit" class="button danger">Delete it</button></form>
            </div>
            <p class="muted small">Archived, it leaves the list and keeps its entries. Deleted, it goes with its entries; no transaction changes.</p>
        </section>
        @endcan
    </div>
@endsection

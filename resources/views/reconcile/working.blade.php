{{--
    Reconcile, step 2 (Keep 0.3, W6; mockups recon-working, recon-difference and
    recon-duplicate): the three figures, what may be missing when the difference isn't
    zero (WM4) with a form to type what the statement has (WM5), and the working list
    as plain check boxes saved with a button (WM3). Works without JavaScript.
--}}
@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Models\Transaction')

@section('title', 'Reconcile '.$account->name)
@section('heading', 'Reconcile')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Accounts' => route('accounts.index'), $account->name => route('accounts.show', $account), 'Reconcile' => null]" />
@endsection

@section('content')
    @php
        $end = $reconciliation->statement_date;
        $difference = $figures->difference();
        $here = route('reconciliations.show', $reconciliation);
        $typedBy = fn (Transaction $t): bool => $t->source === Transaction::TYPED;
    @endphp
    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $account->name }}, statement ending {{ Show::day($end) }}, <span class="amount">{{ $figures->statement->format() }}</span></p>

        <section class="recon-figures stat-strip" aria-label="The three figures">
            <div><p>The statement says</p><strong class="amount">{{ $figures->statement->format() }}</strong><small class="stat-note">Its closing balance</small></div>
            <div><p>Ticked so far</p><strong class="amount">{{ $figures->ticked->format() }}</strong><small class="stat-note">{{ $previous === null ? 'The opening balance' : 'Last statement\'s balance' }} plus what you ticked</small></div>
            <div @class(['is-zero' => $figures->matches(), 'is-off' => ! $figures->matches()])><p>Difference</p><strong class="amount">{{ $difference->format() }}</strong><small class="stat-note">{{ $figures->differenceWords() }}</small></div>
        </section>

        @if ($help !== null)
            <section class="panel" aria-labelledby="likely-title">
                <div class="panel-heading"><div><p class="eyebrow">A difference of {{ $difference->format() }}</p><h2 id="likely-title">What may be missing</h2></div></div>
                <ol class="help-list">
                    @if ($help->amountIsTheDifference === [])
                        <li><strong>Nothing in Keep is {{ $difference->abs()->format() }}.</strong> If the statement shows a charge, fee or interest that Keep doesn't have, add it below.</li>
                    @else
                        <li><strong>{{ count($help->amountIsTheDifference) === 1 ? 'One row is' : 'These rows are' }} {{ $difference->abs()->format() }}.</strong> Ticking one that isn't ticked, or unticking one ticked by mistake, would close the difference:
                            <ul>
                                @foreach ($help->amountIsTheDifference as $item)
                                    @php $t = $item['transaction']; @endphp
                                    <li>{{ $t->payee }}, <time datetime="{{ Show::iso($t->date) }}">{{ Show::monthDay($t->date) }}</time>, <span class="amount">{{ $t->amount()->format() }}</span>{{ $typedBy($t) ? ', typed by you' : '' }}: {{ $item['ticked'] ? 'ticked' : 'not ticked' }}</li>
                                @endforeach
                            </ul>
                        </li>
                    @endif

                    @foreach ($help->duplicates as [$first, $second])
                        @php $typed = $typedBy($first) ? $first : ($typedBy($second) ? $second : null); @endphp
                        <li><strong>Two ticked rows look like one purchase.</strong> {{ $first->payee }}, <span class="amount">{{ $first->amount()->format() }}</span>: <time datetime="{{ Show::iso($first->date) }}">{{ Show::monthDay($first->date) }}</time>{{ $typedBy($first) ? ' (typed by you)' : ($first->import !== null ? ' (from '.$first->import->file_name.')' : '') }} and <time datetime="{{ Show::iso($second->date) }}">{{ Show::monthDay($second->date) }}</time>{{ $typedBy($second) ? ' (typed by you)' : ($second->import !== null ? ' (from '.$second->import->file_name.')' : '') }}. If they are the same, untick {{ $typed !== null ? 'the one you typed' : 'one of them' }} and delete it.
                            @if ($typed !== null)
                                @can('change-household')
                                <a href="{{ route('transactions.delete', [$typed, 'back' => $here]) }}">Delete the one I typed</a>
                                @endcan
                            @endif
                        </li>
                    @endforeach

                    @if ($help->figuresMaySwap())
                        <li><strong>Two figures may be swapped.</strong> The difference, {{ $difference->abs()->format() }}, divides by 9, as it does when two neighbouring digits change places.
                            <ul>
                                <li>The balance you typed, <span class="amount">{{ $help->typedBalance->format() }}</span>@if ($help->balanceMayBe !== null): check it against the statement; it may say <span class="amount">{{ $help->balanceMayBe->format() }}</span>@endif.</li>
                                @foreach ($help->swappedRows as $item)
                                    @php $t = $item['transaction']; @endphp
                                    <li>{{ $t->payee }}, <time datetime="{{ Show::iso($t->date) }}">{{ Show::monthDay($t->date) }}</time>, <span class="amount">{{ $t->amount()->format() }}</span>: the statement may say <span class="amount">{{ $item['may_say']->format() }}</span>.</li>
                                @endforeach
                            </ul>
                        </li>
                    @endif

                    @if ($help->untickedNearTheDate !== [])
                        <li><strong>Not ticked, near the end date.</strong> These may be on next month's statement:
                            <ul>
                                @foreach ($help->untickedNearTheDate as $t)
                                    <li>{{ $t->payee }}, <time datetime="{{ Show::iso($t->date) }}">{{ Show::monthDay($t->date) }}</time>, <span class="amount">{{ $t->amount()->format() }}</span>{{ $typedBy($t) ? ', typed by you' : '' }}</li>
                                @endforeach
                            </ul>
                        </li>
                    @endif
                </ol>

                @can('change-household')
                <form class="stack help-form" method="post" action="{{ route('reconciliations.missing', $reconciliation) }}" novalidate>
                    @csrf
                    <h3>Add what the statement has</h3>
                    <p class="help">A fee, interest or a charge on the statement that Keep doesn't have: type it as the statement shows it. It is added as a transaction you typed, and ticked.</p>
                    <div class="form-grid">
                        <x-anvil-ui::field name="date" label="Date" type="date" :value="old('date', Show::iso($end))" required />
                        <x-anvil-ui::field name="payee" label="Payee" :value="old('payee', '')" autocomplete="off" maxlength="255" required />
                        <x-anvil-ui::field name="amount" label="Amount" :value="old('amount', '')" inputmode="decimal" autocomplete="off" help="A minus sign for money out." required />
                        <x-anvil-ui::field name="memo" label="Memo" :value="old('memo', '')" autocomplete="off" optional />
                        <div class="field">
                            <label for="a-category">Category</label>
                            <select id="a-category" name="category" @error('category') aria-invalid="true" aria-describedby="a-category-error" @enderror>
                                <option value="">Needs a category</option>
                                @include('partials.category-options', ['categories' => $categories, 'selected' => old('category')])
                            </select>
                            @error('category')
                                <p class="error" id="a-category-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="form-actions"><button type="submit" class="button primary">Add it and tick it</button></div>
                </form>
                @endcan
            </section>
        @elseif (! $figures->matches() && $figures->tickedCount > 0)
            <p><a href="{{ route('reconciliations.show', [$reconciliation, 'help' => 1]) }}">Show what may be missing</a></p>
        @endif

        @php $mayChange = Gate::allows('change-household'); @endphp
        @if ($mayChange)
        <form class="stack" method="post" action="{{ route('reconciliations.ticks', $reconciliation) }}" novalidate>
            @csrf
        @else
        {{-- Keep 0.7: a viewer reads the ticks. --}}
        <div class="stack">
        @endif
            <div class="filter-line">
                <p class="work-count">{{ $figures->tickedCount }} of {{ $rows->count() }} ticked</p>
                @if ($mayChange)<p class="kbd-help">Keys: <kbd>Tab</kbd> to the next row, <kbd>Space</kbd> to tick it. Your ticks are kept when you save them.</p>@endif
            </div>

            @if ($rows->isEmpty())
                <p class="muted">{{ $account->name }} has nothing to reconcile on or before {{ Show::day($end) }}.</p>
            @else
                <div class="table-wrap">
                    <table class="txn-table tick-table stack-table">
                        <caption class="visually-hidden">{{ $account->name }}: every transaction not yet reconciled, to {{ Show::day($end) }}.{{ $mayChange ? ' Tick what the statement lists.' : '' }}</caption>
                        <thead><tr><th scope="col" class="col-tick">On the statement</th><th scope="col">Date</th><th scope="col">Payee</th><th scope="col" class="numeric">Amount</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $t)
                                @php $ticked = $t->reconciliation_id === $reconciliation->id; @endphp
                                <tr @class(['is-ticked' => $ticked])>
                                    <td class="col-tick" @unless ($mayChange) data-label="On the statement" @endunless>@if ($mayChange)<input type="checkbox" id="tick-{{ $t->id }}" name="ticked[]" value="{{ $t->id }}" @checked($ticked) aria-label="On the statement: {{ $t->payee }}, {{ Show::monthDay($t->date) }}, {{ $t->amount()->format() }}">@else{{ $ticked ? 'Ticked' : 'Not ticked' }}@endif</td>
                                    <td data-label="Date"><time datetime="{{ Show::iso($t->date) }}">{{ Show::monthDay($t->date) }}</time></td>
                                    <td class="row-lead" data-label="Payee"><span class="payee">{{ $t->payee }}</span>@if ($typedBy($t)) <span class="muted small">Typed by you</span>@endif</td>
                                    <td class="numeric main-amount" data-label="Amount"><span class="amount">{{ $t->amount()->format() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="form-actions">
                @if ($mayChange)
                <button type="submit" class="button {{ $figures->matches() ? 'secondary' : 'primary' }}">Save my ticks</button>
                @if ($figures->matches())
                    <button type="submit" class="button primary" name="then" value="finish">Finish: it matches</button>
                @endif
                @endif
                <a href="{{ route('accounts.show', $account) }}">{{ $mayChange ? 'Leave it for later' : 'Back to '.$account->name }}</a>
            </div>
        @if ($mayChange)
        </form>
        @else
        </div>
        @endif

        <p class="muted small">Starts from {{ $previous === null ? 'the opening balance, '.$figures->start->format().' on '.Show::day($account->opening_date) : 'the '.$previous->statement_date->format('F').' statement\'s balance, '.$figures->start->format() }}. Finishing needs a difference of exactly {{ App\Money\Money::zero()->format() }}.</p>

        @can('change-household')
        <details class="disclosure" id="start-again" @if ($errors->has('balance') || request()->query('restart')) open @endif>
            <summary>Change the statement's date or balance, or start again</summary>
            <div class="stack">
                <form class="stack" method="post" action="{{ route('reconciliations.statement', $reconciliation) }}" novalidate>
                    @csrf
                    <div class="form-grid">
                        <div class="field">
                            <label for="s-date">The statement's end date</label>
                            <input id="s-date" name="date" type="date" value="{{ old('date', Show::iso($end)) }}">
                        </div>
                        <div class="field">
                            <label for="s-balance">Its closing balance</label>
                            <input id="s-balance" name="balance" type="text" inputmode="decimal" autocomplete="off" value="{{ old('balance', App\Reconcile\ReconciliationService::asStatement($account, $figures->statement)->toPlainString()) }}" aria-describedby="s-balance-help">
                            <p class="help" id="s-balance-help">{{ $owed ? 'As the statement prints it: what you owe, as a plus amount.' : 'As the statement prints it.' }}</p>
                        </div>
                    </div>
                    <div class="form-actions"><button type="submit" class="button secondary">Save the date and balance</button></div>
                </form>
                <form method="post" action="{{ route('reconciliations.restart', $reconciliation) }}">
                    @csrf
                    <p class="help">Starting again clears every tick of this statement. The history keeps a record.</p>
                    <button type="submit" class="button secondary">Start again</button>
                </form>
            </div>
        </details>
        @endcan
    </div>
@endsection

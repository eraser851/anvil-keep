@extends('anvil-ui::layouts.app')

{{--
    What repeats (Keep 0.2, plan decision V8; mockup questions VM6 to VM8): detection's
    proposals, each with its rhythm, amount ("about" when it varies), next date and
    what it saw, confirmed or dismissed one by one; flags for a price change and for one
    not seen yet; and what was left out, and why, folded.
--}}

@use('App\Support\Show')
@use('App\Models\RecurringItem')

@section('title', 'What repeats')
@section('heading', 'What repeats')

@section('eyebrow')
    <x-crumbs :trail="['Budget' => route('budget'), 'Bills' => route('bills.index'), 'What repeats' => null]" />
@endsection

@section('actions')
    <x-change-link class="button secondary" href="{{ route('bills.create') }}">Add one by hand</x-change-link>
@endsection

@section('content')
    @php
        $accounts = App\Models\Account::query()->pluck('name', 'id');
        $ended = array_values(array_filter($notProposed, fn ($n) => $n['reason'] === 'ended'));
        $vary = array_values(array_filter($notProposed, fn ($n) => $n['reason'] === 'amounts vary'));
    @endphp
    <div class="stack-lg">
        @include('partials.status')

        @if ($proposals === [] && $confirmed->isEmpty())
            <x-empty-state illustration="proposals" title="Nothing repeats yet" viewer="Keep proposes a bill, a subscription or a paycheck once it has seen it three times (twice for a yearly one).">
                Keep proposes a bill, a subscription or a paycheck once it has seen it three times (twice for a yearly one). Import more months, or add one by hand.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
                    <x-change-link href="{{ route('bills.create') }}">Add one by hand</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <p class="lead">Keep looked through {{ number_format($looked) }} transactions of the last 25 months for the same payee, at about the same amount, at a steady rhythm. Nothing is added until you confirm it; a dismissed one is not offered again.</p>

            <section class="panel" aria-labelledby="found-title">
                <div class="panel-heading"><div><p class="eyebrow">Found in your history</p><h2 id="found-title">{{ count($proposals) === 0 ? 'Nothing new that repeats' : Show::count(count($proposals), 'that repeats', 'that repeat') }}</h2></div></div>
                @if ($proposals === [])
                    <p class="muted">Everything Keep found is confirmed or dismissed. New ones show here as your history grows.</p>
                @else
                    <ul class="proposals">
                        @foreach ($proposals as $p)
                            @php
                                $rise = $p->priceChange !== null && $p->isRise();
                                $flag = $p->priceChange === null ? null : ($p->direction === 'in' ? ($rise ? 'Raised' : 'Lowered') : ($rise ? 'Price rise' : 'Price drop'));
                            @endphp
                            <li>
                                <div>
                                    <p class="what">{{ $p->payee }}, {{ $p->rhythm->label() }}, {{ $p->about ? 'about ' : '' }}{{ $p->amount->abs()->formatUnsigned() }}, {{ $p->notSeenYet ? 'was due around' : 'next around' }} {{ Show::monthDay($p->next) }}</p>
                                    <p class="muted small">{{ RecurringItem::kindName($p->kind) }} · {{ $p->category?->label() ?? 'No category' }} · {{ $accounts[$p->accountId] ?? '' }} · seen {{ $p->seen }} times since {{ Show::shortDay($p->first) }}</p>
                                    @if ($p->notSeenYet || $flag !== null)
                                        <div class="flags">
                                            @if ($p->notSeenYet)<span class="status danger chip off">Not seen yet: due {{ Show::monthDay($p->next) }}</span>@endif
                                            @if ($flag !== null)<span class="status warning chip warn">{{ $flag }}: {{ $p->priceChange['from']->abs()->formatUnsigned() }} to {{ $p->priceChange['to']->abs()->formatUnsigned() }} on {{ Show::monthDay($p->priceChange['date']) }}</span>@endif
                                        </div>
                                    @endif
                                </div>
                                <div class="row-actions">
                                    @can('change-household')
                                    <form method="post" action="{{ route('recurring.confirm') }}">
                                        @csrf
                                        <input type="hidden" name="payee" value="{{ $p->payee }}">
                                        <input type="hidden" name="direction" value="{{ $p->direction }}">
                                        <button type="submit" class="button secondary small">Confirm<span class="visually-hidden"> {{ $p->payee }}</span></button>
                                    </form>
                                    @endcan
                                    @can('change-household')
                                    <form method="post" action="{{ route('recurring.dismiss') }}">
                                        @csrf
                                        <input type="hidden" name="payee" value="{{ $p->payee }}">
                                        <input type="hidden" name="direction" value="{{ $p->direction }}">
                                        <input type="hidden" name="rhythm" value="{{ $p->rhythm->value }}">
                                        <button type="submit" class="button secondary small">Dismiss<span class="visually-hidden"> {{ $p->payee }}</span></button>
                                    </form>
                                    @endcan
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @if ($confirmed->isNotEmpty())
                <section class="panel" aria-labelledby="known-title">
                    <div class="panel-heading"><div><p class="eyebrow">Already on your bills</p><h2 id="known-title">{{ Show::count($confirmed->count(), 'item') }}</h2></div><a href="{{ route('bills.index') }}">The bill calendar</a></div>
                    <p>{{ Show::list($confirmed->map(fn ($i) => $i->name.($i->isActive() ? '' : ' (cancelled)'))->all()) }}.</p>
                </section>
            @endif

            <details class="disclosure">
                <summary>What Keep left out, and why</summary>
                <ul>
                    <li>Transfers between your own accounts (savings, a loan, card payments): not bills. Add one by hand to see it on the calendar.</li>
                    @if ($ended !== [])
                        <li>{{ Show::list(array_map(fn ($n) => $n['payee'].' (stopped after '.Show::shortDay($n['last']).')', $ended)) }}: ended.</li>
                    @endif
                    @if ($vary !== [])
                        <li>{{ Show::list(array_map(fn ($n) => $n['payee'], $vary)) }}: {{ count($vary) === 1 ? 'repeats' : 'repeat' }}, but the amounts vary too much.</li>
                    @endif
                    <li>Seen only once: a yearly one needs two years of history; add it by hand.</li>
                    <li>Groceries, coffee and the like: no steady rhythm.</li>
                </ul>
            </details>
        @endif
    </div>
@endsection

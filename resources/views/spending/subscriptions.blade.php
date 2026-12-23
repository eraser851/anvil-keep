@extends('anvil-ui::layouts.app')

{{--
    Spending › Subscriptions (Keep 0.2, plan decision V9; mockup question VM9): a year is
    exact (the amount times 52, 26, 24, 12, 4 or 1); a month is the year over 12, rounded
    half up to the cent; the yearly total adds the exact yearly amounts. Notes: a price
    rise (found), Not seen yet, Marked to review (set by you). Cancelled ones are folded
    below. Keep 0.3 (WM23): the name is the strongest text, the payee under it, every
    column headed, and the notes sentence-case text with a small mark, not boxes.
--}}

@use('App\Support\Show')

@section('title', 'Subscriptions')
@section('eyebrow', 'Spending')
@section('heading', 'Spending')

@section('actions')
    <a class="button secondary" href="{{ route('recurring.index') }}">What repeats</a>
    <x-change-link class="button primary" href="{{ route('bills.create', ['kind' => 'subscription']) }}">Add one by hand</x-change-link>
@endsection

@section('content')
    @php
        $active = $subscriptions['active'];
        $rises = array_values(array_filter($active, fn ($s) => $s['rise'] !== null));
        $review = array_values(array_filter($active, fn ($s) => $s['item']->review));
    @endphp
    @include('partials.spending-tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($active === [] && $subscriptions['cancelled'] === [])
            <x-empty-state illustration="subscriptions" title="No subscriptions yet" viewer="Streaming, memberships, cloud storage: what repeats shows here with what it costs a year, once someone who can change the household confirms it.">
                Streaming, memberships, cloud storage: once Keep has seen one repeat, it offers it here with what it costs a year. You can add one by hand too.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('bills.create', ['kind' => 'subscription']) }}">Add one by hand</x-change-link>
                    <a href="{{ route('recurring.index') }}">What repeats{{ $proposals > 0 ? ' ('.$proposals.')' : '' }}</a>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="stat-strip" aria-label="Subscriptions">
                <div><p>A year</p><strong class="amount">{{ $subscriptions['yearly']->format() }}</strong><small class="stat-note">{{ Show::count(count($active), 'subscription') }}</small></div>
                <div><p>A month</p><strong class="amount">{{ $subscriptions['monthly']->format() }}</strong><small class="stat-note">The yearly total over 12</small></div>
                <div><p>Price rises</p><strong>{{ count($rises) }}</strong><small class="stat-note">@if ($rises === []) None seen @else {{ Show::list(array_map(fn ($s) => $s['item']->name.', '.$s['rise']['date']->format('F j'), $rises)) }} @endif</small></div>
                <div><p>To review</p><strong>{{ count($review) }}</strong><small class="stat-note">@if ($review === []) None flagged @else {{ Show::list(array_map(fn ($s) => $s['item']->name, $review)) }} @endif</small></div>
            </section>

            <section class="panel" aria-labelledby="subs-title">
                <div class="panel-heading"><div><p class="eyebrow">Active</p><h2 id="subs-title">Subscriptions</h2><p class="muted small">A year is exact: the amount times 52, 26, 24, 12, 4 or 1 by its rhythm. A month is the year over 12, to the cent. Keep doesn't guess what you use; the Review flag is yours.</p></div></div>
                @if ($active === [])
                    <p class="muted">No active subscriptions.</p>
                @else
                    <div class="table-wrap">
                        <table class="subs-table stack-table">
                            <caption class="visually-hidden">Active subscriptions: how often, the amount, a month, a year, the next date and notes</caption>
                            <thead><tr><th scope="col">Name</th><th scope="col">How often</th><th scope="col" class="numeric">Amount</th><th scope="col" class="numeric">A month</th><th scope="col" class="numeric">A year</th><th scope="col">Next</th><th scope="col">Notes</th></tr></thead>
                            <tbody>
                                @foreach ($active as $s)
                                    @php $item = $s['item']; @endphp
                                    <tr>
                                        <th scope="row" class="row-name" data-label="Name">
                                            <x-change-link :text="true" class="sub-name" href="{{ route('bills.edit', $item) }}">{{ $item->name }}</x-change-link>
                                            @if ($item->payee !== null && $item->payee !== $item->name)<span class="sub-payee">{{ $item->payee }}</span>@endif
                                        </th>
                                        <td data-label="How often">{{ $item->rhythm->label() }}</td>
                                        <td class="numeric" data-label="Amount"><span class="amount">{{ $item->amount()->abs()->format() }}</span></td>
                                        <td class="numeric" data-label="A month"><span class="amount">{{ $s['monthly']->format() }}</span></td>
                                        <td class="numeric" data-label="A year"><span class="amount">{{ $s['annual']->format() }}</span></td>
                                        <td data-label="Next">@if ($item->next_date !== null)<time datetime="{{ Show::iso($item->next_date) }}">{{ Show::shortDay($item->next_date) }}</time>@endif</td>
                                        <td data-label="Notes">
                                            @if ($s['rise'] === null && ! $item->review && ! $s['not_seen_yet'])
                                                <span class="muted">—</span>
                                            @endif
                                            @if ($s['rise'] !== null)<span class="note-text is-warning">Price went up {{ Show::monthDay($s['rise']['date']) }}, {{ $s['rise']['from']->abs()->formatUnsigned() }} to {{ $s['rise']['to']->abs()->formatUnsigned() }}</span>@endif
                                            @if ($s['not_seen_yet'])<span class="note-text is-danger">Not seen yet: expected {{ Show::monthDay($item->next_date) }}</span>@endif
                                            @if ($item->review)<span class="note-text">Marked to review</span>@endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr><td>Total</td><td></td><td></td><td class="numeric" data-label="A month"><span class="amount">{{ $subscriptions['monthly']->format() }}</span></td><td class="numeric" data-label="A year"><span class="amount">{{ $subscriptions['yearly']->format() }}</span></td><td></td><td></td></tr></tfoot>
                        </table>
                    </div>
                @endif
            </section>

            @if ($subscriptions['cancelled'] !== [])
                <details class="disclosure">
                    <summary>Cancelled ({{ count($subscriptions['cancelled']) }})</summary>
                    @foreach ($subscriptions['cancelled'] as $item)
                        @php $last = App\Models\Transaction::query()->where('account_id', $item->account_id)->where('payee', $item->payee)->max('date'); @endphp
                        <p><x-change-link :text="true" href="{{ route('bills.edit', $item) }}">{{ $item->name }}</x-change-link>: {{ $item->amount()->abs()->formatUnsigned() }} {{ $item->rhythm->label() }}@if ($last !== null), last paid {{ Show::shortDay($last) }}@endif, marked cancelled {{ Show::shortDay($item->cancelled_on) }}. Not counted in the totals.</p>
                    @endforeach
                </details>
            @endif
        @endif
    </div>
@endsection

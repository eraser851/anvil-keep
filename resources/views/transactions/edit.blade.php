@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Models\Transaction')

@section('title', $transaction->payee)
@section('heading', $transaction->payee)

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), $transaction->account->name => route('accounts.show', $transaction->account), $transaction->payee => null]" />
@endsection

@section('content')
    @php
        $peer = $transaction->peer;
        $transfer = $transaction->isTransfer();
        $lines = $split || $splitting;
    @endphp
    @include('partials.status')

    @unless ($readOnly)
        @include('partials.rule-offer')
    @endunless

    {{-- Split lines need the page's whole width; the history then follows below. --}}
    <div @class(['page-grid' => ! $lines, 'stack-lg' => $lines])>
        <div class="stack-lg">
            @if ($readOnly)
                {{-- Keep 0.7: a viewer reads the page; there is nothing on it to change or send. --}}
                @include('transactions.read')
            @else
            <section class="panel" aria-label="The transaction">
                <form class="stack-lg" method="post" action="{{ route('transactions.update', $transaction) }}" novalidate>
                    @csrf
                    @method('PUT')
                    @if ($lines)
                        {{-- Enter in a field presses the form's first submit button. This one saves, so a line's
                             "Remove" never can; it is out of the tab order and hidden, as the real button follows (Keep 0.3). --}}
                        <div class="visually-hidden" aria-hidden="true"><button type="submit" tabindex="-1">{{ $splitting ? 'Split it' : 'Save changes' }}</button></div>
                    @endif

                    @if (session('reconciled_ask') && $transaction->isReconciled())
                        <div class="notice warning" role="alert">
                            <strong>This transaction is reconciled.</strong>
                            It is on the statement of {{ Show::day($transaction->reconciled_on) }}, which matched to the cent. Changing its amount, date or account, or deleting it, makes that statement no longer add up; Keep will mark it <q>Changed since</q> so you can check it. A category, payee or memo can change freely. It was {{ $transaction->amount()->formatSigned() }} on {{ Show::shortDay($transaction->date) }} in {{ $transaction->account->name }} when you last saved it.
                        </div>
                    @endif

                    @if ($transfer && $peer !== null)
                        <div class="notice info" role="note">
                            <strong>A transfer {{ $transaction->amount()->isNegative() ? 'to' : 'from' }} {{ $peer->account->name }}</strong>
                            Linked with <a href="{{ route('transactions.edit', $peer) }}">{{ $peer->payee }}</a> on {{ Show::shortDay($peer->date) }} ({{ $peer->amount()->formatSigned() }}). It moves money between the two balances and isn't counted as money in or out.
                        </div>
                    @endif

                    @include('transactions.fields', ['values' => $values, 'accounts' => $accounts, 'categories' => $categories, 'current' => $transaction->category, 'transfer' => $transfer, 'split' => $lines])

                    @if ($lines)
                        @include('transactions.split-lines', ['rows' => $rows, 'categories' => $categories, 'total' => $transaction->amount(), 'out' => $transaction->amount()->isNegative()])
                    @endif

                    {{-- Keep 0.6: its tax tags, and the tax year they count in. --}}
                    @include('transactions.tags', ['tagging' => $tagging])

                    <dl class="facts">
                        @include('transactions.facts', ['transaction' => $transaction, 'tagging' => $tagging])
                    </dl>

                    @if ($split && $tagging !== null && $tagging['shared'] !== [])
                        {{-- Sent with "Undo the split" (the form below), not with "Save changes". --}}
                        <label class="choice"><input type="checkbox" name="keep_tags" value="1" form="unsplit-form" checked><span>Keep the tax tags every line shares ({{ implode(', ', $tagging['shared']) }}) if you undo the split</span></label>
                        <input type="hidden" name="asked" value="1" form="unsplit-form">
                    @endif

                    <div class="form-actions">
                        @if (session('reconciled_ask') && $transaction->isReconciled())
                            <button type="submit" class="button primary" name="reconciled_ok" value="1">Change it anyway</button>
                            <a class="button secondary" href="{{ route('transactions.edit', $transaction) }}">Keep it as reconciled</a>
                        @else
                        <button type="submit" class="button primary">{{ $splitting ? 'Split it' : 'Save changes' }}</button>
                        <a class="button secondary" href="{{ $splitting ? route('transactions.edit', $transaction) : route('accounts.show', $transaction->account) }}">Cancel</a>
                        @endif
                        @if ($split)
                            <button type="submit" class="button secondary" form="unsplit-form">Undo the split</button>
                        @endif
                    </div>
                </form>
                @if ($split)
                    <form id="unsplit-form" method="post" action="{{ route('transactions.unsplit', $transaction) }}">@csrf
                    </form>
                @endif
            </section>
            @endif

            {{-- Keep 0.4 (X15): the files kept with it. --}}
            @unless ($splitting)
                @include('transactions.attachments', ['transaction' => $transaction, 'adders' => $adders, 'tooLarge' => $tooLarge, 'vaultLocked' => $vaultLocked, 'readOnly' => $readOnly])
            @endunless

            @if ($effect !== [])
                <section class="panel" aria-labelledby="effect-title">
                    <div class="panel-heading"><div><p class="eyebrow">In {{ $transaction->date->format('F') }}</p><h2 id="effect-title">What the split changes</h2></div></div>
                    <dl class="facts">
                        @foreach ($effect as $row)
                            <dt>{{ $row['category']->label() }}</dt><dd><span class="amount">{{ $row['now']->format() }}</span> <span class="muted">({{ $row['before']->format() }} before)</span></dd>
                        @endforeach
                    </dl>
                    <p class="muted small">Spending, the budget and Home count each line in its own category.</p>
                </section>
            @endif

            @unless ($splitting || $readOnly)
                <section class="panel" aria-labelledby="more-title">
                    <div class="panel-heading"><div><p class="eyebrow">More</p><h2 id="more-title">Other changes</h2></div></div>
                    <div class="stack">
                        @if ($transfer)
                            <p>Unlinked, the two become ordinary transactions again, each needing a category.@if ($peer?->source === Transaction::OTHER_SIDE) The other side, which Keep added, is deleted.@endif</p>
                            <div class="form-actions">
                                <form method="post" action="{{ route('transactions.unlink', $transaction) }}">
                                    @csrf
                                    <button type="submit" class="button secondary">Unlink the transfer</button>
                                </form>
                                <a class="button danger" href="{{ route('transactions.delete', $transaction) }}">Delete this transaction</a>
                            </div>
                        @else
                            <p>A payment to one of your own accounts (a card, savings, a loan) is a transfer, not spending.@unless ($split) One that is several kinds of spending, a shop's groceries and a kettle, can be split into categories.@endunless</p>
                            <div class="form-actions">
                                @unless ($split)
                                    <a class="button secondary" href="{{ route('transactions.split', $transaction) }}">Split it</a>
                                    <a class="button secondary" href="{{ route('transactions.transfer', $transaction) }}">Mark as a transfer</a>
                                @endunless
                                <a class="button danger" href="{{ route('transactions.delete', $transaction) }}">Delete this transaction</a>
                            </div>
                        @endif
                    </div>
                </section>
            @endunless
        </div>

        <section class="panel" aria-labelledby="history-title">
            <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="history-title">Changes to this transaction</h2><p class="muted small">Newest first. Every change is kept, including a delete.</p></div></div>
            <ol class="history">
                @foreach ($history as $item)
                    <li>
                        <p class="when"><time datetime="{{ $item['when']->toIso8601String() }}">{{ Show::moment($item['when']) }}</time>@if ($item['who'] !== null) · {{ $item['who'] }}@endif</p>
                        <p>{{ $item['text'] }}</p>
                    </li>
                @endforeach
            </ol>
        </section>
    </div>
@endsection

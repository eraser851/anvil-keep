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
    @endphp
    @include('partials.status')

    <div class="page-grid">
        <div class="stack-lg">
            <section class="panel" aria-label="The transaction">
                <form class="stack-lg" method="post" action="{{ route('transactions.update', $transaction) }}" novalidate>
                    @csrf
                    @method('PUT')

                    @if ($transfer && $peer !== null)
                        <div class="notice info" role="note">
                            <strong>A transfer {{ $transaction->amount()->isNegative() ? 'to' : 'from' }} {{ $peer->account->name }}</strong>
                            Linked with <a href="{{ route('transactions.edit', $peer) }}">{{ $peer->payee }}</a> on {{ Show::shortDay($peer->date) }} ({{ $peer->amount()->formatSigned() }}). It moves money between the two balances and isn't counted as money in or out.
                        </div>
                    @endif

                    @include('transactions.fields', ['values' => $values, 'accounts' => $accounts, 'categories' => $categories, 'current' => $transaction->category, 'transfer' => $transfer])

                    <dl class="facts">
                        @if ($transaction->bank_text !== null)
                            <dt>From the bank</dt><dd>{{ $transaction->bank_text }}</dd>
                        @endif
                        @if ($transaction->isImported() && $transaction->import !== null)
                            <dt>Imported</dt><dd>{{ Show::longMoment($transaction->import->imported_at) }}, from <a href="{{ route('imports.show', $transaction->import) }}">{{ $transaction->import->file_name }}</a>@if ($transaction->import_line !== null), row {{ $transaction->import_line }}@endif</dd>
                        @elseif ($transaction->source === Transaction::OTHER_SIDE)
                            <dt>Added</dt><dd>By Keep, as the other side of a transfer</dd>
                        @else
                            <dt>Added</dt><dd>By hand</dd>
                        @endif
                    </dl>

                    <div class="form-actions">
                        <button type="submit" class="button primary">Save changes</button>
                        <a class="button secondary" href="{{ route('accounts.show', $transaction->account) }}">Cancel</a>
                    </div>
                </form>
            </section>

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
                        <p>A payment to one of your own accounts (a card, savings, a loan) is a transfer, not spending.</p>
                        <div class="form-actions">
                            <a class="button secondary" href="{{ route('transactions.transfer', $transaction) }}">Mark as a transfer</a>
                            <a class="button danger" href="{{ route('transactions.delete', $transaction) }}">Delete this transaction</a>
                        </div>
                    @endif
                </div>
            </section>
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

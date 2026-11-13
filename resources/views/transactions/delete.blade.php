@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Delete this transaction?')
@section('heading', 'Delete this transaction?')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), $transaction->account->name => route('accounts.show', $transaction->account), $transaction->payee => route('transactions.edit', $transaction), 'Delete' => null]" />
@endsection

@section('content')
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel stack" aria-label="The transaction to delete">
            <dl class="facts">
                <dt>Date</dt><dd>{{ Show::day($transaction->date) }}</dd>
                <dt>Account</dt><dd>{{ $transaction->account->name }}</dd>
                <dt>Payee</dt><dd>{{ $transaction->payee }}</dd>
                <dt>Amount</dt><dd><span class="amount">{{ $transaction->amount()->formatSigned() }}</span></dd>
                <dt>Category</dt><dd>{{ $transaction->isTransfer() ? 'Transfer' : ($transaction->category?->label() ?? 'Needs a category') }}</dd>
                @if ($transaction->isImported() && $transaction->import !== null)
                    <dt>From</dt><dd>{{ $transaction->import->file_name }}, imported {{ Show::day($transaction->import->imported_at) }}</dd>
                @endif
            </dl>

            <p>{{ $transaction->account->name }}'s balance goes from <strong class="amount">{{ $preview['balance_before']->format() }}</strong> to <strong class="amount">{{ $preview['balance_after']->format() }}</strong>.</p>

            @if ($preview['imported'])
                <div class="notice info" role="note"><strong>It came from an import</strong>If a file you import later has this transaction in it again, Keep shows it as a possible duplicate of the one you deleted, so it doesn't quietly come back.</div>
            @endif

            @if ($preview['other_side'] === 'deleted')
                <div class="notice warning" role="note"><strong>It is a transfer</strong>The other side, in {{ $transaction->peer->account->name }}, was added by Keep, so it is deleted too.</div>
            @elseif ($preview['other_side'] === 'unlinked')
                <div class="notice warning" role="note"><strong>It is a transfer</strong>The other side, in {{ $transaction->peer->account->name }}, stays, unlinked, and needs a category.</div>
            @endif

            @if ($transaction->isReconciled())
                <div class="notice warning" role="alert"><strong>This transaction is reconciled.</strong>It is on the statement of {{ Show::day($transaction->reconciled_on) }}, which matched to the cent. Deleting it makes that statement no longer add up; Keep will mark it <q>Changed since</q> so you can check it.</div>
            @endif

            <p class="muted">The change history keeps a record that it was deleted, and what it said.</p>

            <form class="form-actions" method="post" action="{{ route('transactions.destroy', $transaction) }}" novalidate>
                @csrf
                @method('DELETE')
                @if ($back !== null)
                    <input type="hidden" name="back" value="{{ $back }}">
                @endif
                @if ($transaction->isReconciled())
                    <input type="hidden" name="reconciled_ok" value="1">
                @endif
                <button type="submit" class="button danger">{{ $transaction->isReconciled() ? 'Delete it anyway' : 'Delete transaction' }}</button>
                <a class="button secondary" href="{{ $back ?? route('transactions.edit', $transaction) }}">{{ $transaction->isReconciled() ? 'Keep it as reconciled' : 'Keep it' }}</a>
            </form>
        </section>
    </div>
@endsection

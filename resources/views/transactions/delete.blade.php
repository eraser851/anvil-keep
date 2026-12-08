@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@php
    // Keep 0.4 (X15): "and its 2 attachments?"
    $files = $preview['attachments'];
    $question = $files === [] ? 'Delete this transaction?' : 'Delete this transaction and '.(count($files) === 1 ? 'its attachment?' : 'its '.count($files).' attachments?');
@endphp

@section('title', $question)
@section('heading', $question)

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
                {{-- A split transaction has no category of its own: its lines have (Keep 0.4, step 11). --}}
                @if (! $transaction->isTransfer() && $transaction->splits->isNotEmpty())
                    <dt>Category</dt><dd>Split: @foreach ($transaction->splits as $line){{ $line->category?->label() ?? 'Needs a category' }} <span class="amount">{{ $line->amount()->formatSigned() }}</span>{{ $loop->last ? '' : '; ' }}@endforeach</dd>
                @else
                    <dt>Category</dt><dd>{{ $transaction->isTransfer() ? 'Transfer' : ($transaction->category?->label() ?? 'Needs a category') }}</dd>
                @endif
                @if ($transaction->isImported() && $transaction->import !== null)
                    <dt>From</dt><dd>{{ $transaction->import->file_name }}, imported {{ Show::day($transaction->import->imported_at) }}</dd>
                @endif
            </dl>

            <p>{{ $transaction->account->name }}'s balance goes from <strong class="amount">{{ $preview['balance_before']->format() }}</strong> to <strong class="amount">{{ $preview['balance_after']->format() }}</strong>.</p>

            @if ($files !== [] || $preview['other_side_attachments'] > 0)
                <div class="notice warning" role="note"><strong>{{ $files === [] ? 'The other side has files attached' : (count($files) === 1 ? 'A file is attached to it' : count($files).' files are attached to it') }}</strong>@if ($files !== []){{ Show::list($files) }} {{ count($files) === 1 ? 'is' : 'are' }} removed with it.@endif @if ($preview['other_side_attachments'] > 0)The other side's {{ Show::count($preview['other_side_attachments'], 'file') }} {{ $preview['other_side_attachments'] === 1 ? 'goes' : 'go' }} with it too.@endif Each is deleted from the data folder unless another transaction has the same file attached; a backup made before now still has {{ count($files) + $preview['other_side_attachments'] === 1 ? 'it' : 'them' }}.</div>
            @endif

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
                <button type="submit" class="button danger">{{ $transaction->isReconciled() ? 'Delete it anyway' : ($files === [] ? 'Delete transaction' : 'Delete transaction and files') }}</button>
                <a class="button secondary" href="{{ $back ?? route('transactions.edit', $transaction) }}">{{ $transaction->isReconciled() ? 'Keep it as reconciled' : 'Keep it' }}</a>
            </form>
        </section>
    </div>
@endsection

@extends('anvil-ui::layouts.app')

{{--
    "Remove" asks first (Keep 0.4, X15): the file, what happens to it, and the button.
--}}

@use('App\Support\Show')

@section('title', 'Remove '.$attachment->original_name.'?')
@section('heading', 'Remove this file?')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), $transaction->account->name => route('accounts.show', $transaction->account), $transaction->payee => route('transactions.edit', $transaction), 'Remove a file' => null]" />
@endsection

@section('content')
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel stack" aria-label="The file to remove">
            <dl class="facts">
                <dt>File</dt><dd class="file-name">{{ $attachment->original_name }}</dd>
                <dt>Type and size</dt><dd>{{ $attachment->typeLabel() }}, {{ $attachment->size() }}</dd>
                <dt>Added</dt><dd>{{ Show::moment($attachment->created_at) }}</dd>
                <dt>Attached to</dt><dd>{{ $transaction->payee }}, {{ Show::shortDay($transaction->date) }}, <span class="amount">{{ $transaction->amount()->formatSigned() }}</span>, in {{ $transaction->account->name }}</dd>
            </dl>

            <p>The file is taken off this transaction and deleted from the data folder, unless another transaction has the same file attached. The transaction itself doesn't change. A backup made before now still has it.</p>
            <p class="muted">The change history keeps a record that it was removed, and its name.</p>

            <form class="form-actions" method="post" action="{{ route('transactions.attachments.destroy', [$transaction, $attachment]) }}" novalidate>
                @csrf
                @method('DELETE')
                <button type="submit" class="button danger">Remove the file</button>
                <a class="button secondary" href="{{ route('transactions.edit', $transaction) }}#files">Keep it</a>
            </form>
        </section>
    </div>
@endsection

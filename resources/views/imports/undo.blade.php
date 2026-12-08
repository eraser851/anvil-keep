@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Undo this import?')
@section('heading', 'Undo this import?')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), 'Undo' => null]" />
@endsection

@section('content')
    @php
        $changed = $summary->categorized > 0 || $summary->renamed > 0 || $summary->transfers > 0;
        $removedIn = collect($summary->otherSidesRemoved)->map(fn ($t) => $t->account->name)->unique()->values()->all();
        $unlinkedIn = collect($summary->otherSidesUnlinked)->map(fn ($t) => $t->account->name)->unique()->values()->all();
        $list = static fn (array $names): string => count($names) <= 1 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    @endphp
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel stack" aria-label="The import">
            <dl class="facts">
                <dt>File</dt><dd>{{ $import->file_name }}</dd>
                <dt>Into</dt><dd>{{ $names }}</dd>
                <dt>Imported</dt><dd>{{ Show::moment($import->imported_at) }}@if ($by !== null), by {{ $by }}@endif</dd>
                <dt>Added</dt><dd>{{ Show::count($summary->transactionCount, 'transaction') }}@if ($first !== null && $last !== null), {{ Show::shortDay($first) }} to {{ Show::shortDay($last) }}@endif</dd>
            </dl>

            <p>Undoing removes {{ $summary->transactionCount === 1 ? 'it' : 'all '.$summary->transactionCount.', together' }}.@foreach ($summary->balances as $balance) {{ $balance['account']->name }}'s balance goes from <strong class="amount">{{ $balance['before']->format() }}</strong> to <strong class="amount">{{ $balance['after']->format() }}</strong>.@endforeach</p>

            @if ($summary->deletedSince > 0)
                <p class="muted">{{ Show::count($summary->deletedSince, 'transaction') }} it added {{ $summary->deletedSince === 1 ? 'was' : 'were' }} deleted since, so {{ $summary->deletedSince === 1 ? 'it is' : 'they are' }} already gone.</p>
            @endif

            @if ($summary->attachments > 0)
                <div class="notice warning" role="note"><strong>{{ $summary->attachments === 1 ? 'A file is attached to one of them' : $summary->attachments.' files are attached to them' }}</strong>{{ $summary->attachments === 1 ? 'It is removed with its transaction' : 'They are removed with their transactions' }}, and deleted from the data folder unless another transaction uses the same file. A backup made before the undo still has {{ $summary->attachments === 1 ? 'it' : 'them' }}.</div>
            @endif

            @if ($changed)
                <div class="notice warning" role="note"><strong>Some of them have changed since</strong>
                    <ul>
                        @if ($summary->categorized > 0 || $summary->renamed > 0)
                            <li>{{ trim(($summary->categorized > 0 ? Show::count($summary->categorized, 'was', 'were').' given a category' : '').($summary->categorized > 0 && $summary->renamed > 0 ? ', and ' : '').($summary->renamed > 0 ? Show::count($summary->renamed, 'payee').' renamed' : '')) }}. Those changes go with them.</li>
                        @endif
                        @if ($summary->transfers > 0)
                            <li>{{ Show::count($summary->transfers, 'was', 'were') }} marked as {{ $summary->transfers === 1 ? 'a transfer' : 'transfers' }}.@if ($removedIn !== []) The other {{ count($summary->otherSidesRemoved) === 1 ? 'side' : 'sides' }} Keep added in {{ $list($removedIn) }} {{ count($summary->otherSidesRemoved) === 1 ? 'goes' : 'go' }} too.@endif @if ($unlinkedIn !== []) The other {{ count($summary->otherSidesUnlinked) === 1 ? 'side' : 'sides' }} in {{ $list($unlinkedIn) }} came from another import or {{ count($summary->otherSidesUnlinked) === 1 ? 'was' : 'were' }} typed in, so {{ count($summary->otherSidesUnlinked) === 1 ? 'it stays' : 'they stay' }}, unlinked, and {{ count($summary->otherSidesUnlinked) === 1 ? 'needs' : 'need' }} a category.@endif</li>
                        @endif
                    </ul>
                </div>
            @endif

            <p class="muted">The change history keeps a record of the import and of the undo. Transactions you typed in yourself are not touched{{ $matched > 0 ? ', except that the '.($matched === 1 ? 'one' : $matched).' this import matched with the bank\'s rows '.($matched === 1 ? 'gives' : 'give').' back the bank\'s text and id' : '' }}.</p>

            <form class="form-actions" method="post" action="{{ route('imports.undo.store', $import) }}" novalidate>
                @csrf
                <button type="submit" class="button danger">Undo this import</button>
                <a class="button secondary" href="{{ route('imports.show', $import) }}">Keep the import</a>
            </form>
        </section>
    </div>
@endsection

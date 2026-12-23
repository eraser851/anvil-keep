@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Imports')
@section('eyebrow', 'Spending')
@section('heading', 'Imports')

@section('actions')
    <x-change-link class="button primary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
@endsection

@section('content')
    @include('partials.spending-tabs')

    <div class="stack-lg">
        @include('partials.status')

        @if ($activityFiles > 0)
            {{-- Keep 0.5: an investment account's activity files are listed and undone with the investments. --}}
            <p class="muted">Activity files imported into investment accounts are listed, and undone as a whole, under <a href="{{ route('plan.investments.activity.imports') }}">Plan › Investments › Activity › Imports</a>.</p>
        @endif

        @if ($imports->isEmpty())
            <x-empty-state illustration="imports" title="No imports yet" viewer="A statement someone imports from the bank is listed here, with every row that came in.">
                Import a statement you downloaded from your bank: OFX, QFX or CSV. You see every row before anything is added, and an import can be undone.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('imports.create') }}">Import a statement</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-labelledby="hist-title">
                <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="hist-title">Every import</h2><p class="muted small">Newest first. An import is undone as a whole, at any time: undoing one removes only what it added.</p></div></div>
                <div class="table-wrap">
                    <table class="stack-table">
                        <caption class="visually-hidden">Every import, newest first</caption>
                        <thead><tr><th scope="col">When</th><th scope="col">File</th><th scope="col">Into</th><th scope="col">What happened</th><th scope="col"><span class="visually-hidden">Undo</span></th></tr></thead>
                        <tbody>
                            @foreach ($imports as $import)
                                @php
                                    $parts = [($import->isUndone() ? $import->removed_count : $import->added_count).' added'];
                                    $split = ($perStatement[$import->id] ?? collect())->pluck('total')->map(fn ($n) => (int) $n);
                                    if ($split->count() > 1) {
                                        $parts[0] .= ' ('.$split->implode(' and ').')';
                                    }
                                    if ($import->skipped_count > 0) {
                                        $parts[] = Show::count($import->skipped_count, 'possible duplicate').' skipped';
                                    }
                                    if ($import->already_count > 0) {
                                        $parts[] = $import->already_count.' already in Keep';
                                    }
                                    if ($import->before_opening_count > 0) {
                                        $parts[] = $import->before_opening_count.' before the opening date';
                                    }
                                    if ($import->unreadable_count > 0) {
                                        $parts[] = $import->unreadable_count.' not read';
                                    }
                                @endphp
                                <tr>
                                    <td><strong>{{ Show::moment($import->imported_at) }}</strong></td>
                                    <td data-label="File"><a class="file-line" href="{{ route('imports.show', $import) }}">{{ $import->file_name }}</a><span class="meta">{{ strtoupper($import->format) }}</span></td>
                                    <td data-label="Into">{{ $history->accountNames($import) }}</td>
                                    <td data-label="Result">{{ implode(' · ', $parts) }}@if ($import->isUndone()) <span class="status neutral chip">Undone {{ Show::moment($import->undone_at) }}</span>@endif</td>
                                    <td class="actions-cell">@unless ($import->isUndone())<div class="row-actions"><x-change-link class="button secondary small" href="{{ route('imports.undo', $import) }}">Undo</x-change-link></div>@endunless</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
@endsection

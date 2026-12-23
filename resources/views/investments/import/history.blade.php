@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Plan › Investments › Activity › Imports (Keep 0.5, plan section G, the follow-up to step
    10): the activity files imported, newest first, of one investment account or all, each
    with what it added and "Undo" while it isn't undone.
      files     ActivityImports::list(); into  file id => the accounts it went into
      accounts  the investment accounts; account  the one chosen, or null
      still     file id => how many of its activities are still there
--}}

@section('title', 'Past activity imports')
@section('heading', 'Past activity imports')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), 'Imports' => null]" />
@endsection

@section('actions')
    <x-change-link class="button primary" href="{{ route('plan.investments.activity.import', array_filter(['account' => $account])) }}">Import activity</x-change-link>
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        @if ($accounts->isNotEmpty())
            <form class="controls" method="get" action="{{ route('plan.investments.activity.imports') }}">
                <div class="field">
                    <label for="ih-account">Account</label>
                    <select id="ih-account" name="account">
                        <option value="">All investment accounts</option>
                        @foreach ($accounts as $a)
                            <option value="{{ $a->id }}" @selected($account === $a->id)>{{ $a->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="button secondary">Show</button>
            </form>
        @endif

        @if ($files->isEmpty())
            <x-empty-state illustration="imports" title="No activity files imported{{ $account === null ? '' : ' into this account' }}">
                A broker's or an exchange's activity file you import is listed here, and can be undone as a whole: undoing it removes only the activity it added.
                <x-slot:actions>
                    <x-change-link class="button primary" href="{{ route('plan.investments.activity.import', array_filter(['account' => $account])) }}">Import activity</x-change-link>
                </x-slot:actions>
            </x-empty-state>
        @else
            <section class="panel" aria-labelledby="ih-title">
                <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="ih-title">Activity files</h2><p class="muted small">Newest first. A file is undone as a whole: its activities go, with their cash and both halves of each transfer it added, and the lots are worked out again. Activity you typed yourself stays.</p></div></div>
                <div class="table-wrap">
                    <table class="stack-table">
                        <caption class="visually-hidden">The activity files imported, newest first</caption>
                        <thead><tr><th scope="col">When</th><th scope="col">File</th><th scope="col">Into</th><th scope="col">What happened</th><th scope="col"><span class="visually-hidden">Undo</span></th></tr></thead>
                        <tbody>
                            @foreach ($files as $file)
                                @php
                                    $parts = [Show::count($file->isUndone() ? $file->removed_count : $file->added_count, 'row').($file->isUndone() ? ' removed' : ' imported')];
                                    if (! $file->isUndone() && ($still[$file->id] ?? 0) < $file->added_count && ($still[$file->id] ?? 0) === 0) {
                                        $parts[] = 'its activity was removed since';
                                    }
                                    if ($file->duplicate_count > 0) {
                                        $parts[] = Show::count($file->duplicate_count, 'duplicate').' left out';
                                    }
                                    if ($file->already_count > 0) {
                                        $parts[] = $file->already_count.' already in Keep';
                                    }
                                    if ($file->skipped_count > 0) {
                                        $parts[] = $file->skipped_count.' not imported';
                                    }
                                    if ($file->unreadable_count > 0) {
                                        $parts[] = $file->unreadable_count.' not read';
                                    }
                                @endphp
                                <tr>
                                    <td><strong>{{ Show::moment($file->imported_at) }}</strong></td>
                                    <td data-label="File"><span class="file-line">{{ $file->file_name }}</span><span class="meta">{{ Show::count($file->row_count, 'row') }}</span></td>
                                    <td data-label="Into">{{ $into[$file->id] }}</td>
                                    <td data-label="Result">{{ implode(' · ', $parts) }}@if ($file->isUndone()) <span class="status neutral chip">Undone {{ Show::moment($file->undone_at) }}</span>@endif</td>
                                    <td class="actions-cell">@unless ($file->isUndone())<div class="row-actions"><x-change-link class="button secondary small" href="{{ route('plan.investments.activity.imports.undo', $file->id) }}" aria-label="Undo the import of {{ $file->file_name }}">Undo</x-change-link></div>@endunless</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
    @include('partials.advice-foot')
@endsection

@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Imports\RowStatus')
@use('App\Imports\StatementPreview')
@use('App\Imports\StatementWords')
@use('App\Imports\ReviewNotes')

@section('title', 'Review before importing')
@section('heading', 'Review before importing')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), 'Import a statement' => null]" />
@endsection

@section('content')
    @php
        $csv = $preview->format === 'csv';
        $new = $preview->count(RowStatus::ADDED);
        $duplicates = $preview->count(RowStatus::DUPLICATE_SKIPPED, RowStatus::DUPLICATE_KEPT);
        $unreadable = $preview->count(RowStatus::UNREADABLE);
        $already = $preview->count(RowStatus::ALREADY);
        $before = $preview->count(RowStatus::BEFORE_OPENING);
        $skippedAccounts = $preview->count(RowStatus::ACCOUNT_SKIPPED);
    @endphp

    @php $fromApp = $preview->isFromApp(); @endphp
    @include('imports.steps', ['at' => 3, 'second' => $fromApp ? 'Match the categories' : ($csv ? 'Match the columns' : 'Match the accounts')])

    <form class="stack-lg" method="post" action="{{ route('imports.pending.commit', $pending->token) }}" novalidate>
        @csrf
        @include('partials.status')

        @if ($preview->importedBefore !== null || $preview->notes !== [])
            <div class="notice info" role="status">
                <strong>Keep noticed</strong>
                <ul>
                    @foreach ($preview->notes as $note)
                        <li>{{ $note }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Keep 0.3 (W11, WM16): what needs a category, as work to do, with a filter that needs no script. --}}
        @php $needing = count(array_filter($pickers, fn ($c) => $c === null)); @endphp
        @if ($pickers !== [])
            <section class="panel" aria-label="Work to do">
                <div class="filter-line">
                    @if ($needing > 0)
                        <p class="work-count">{{ $needing }} {{ $needing === 1 ? 'needs' : 'need' }} a category</p>
                        @if ($onlyNeeds)
                            <a href="{{ route('imports.pending.review', $pending->token) }}">Show every row</a>
                        @else
                            <a href="{{ route('imports.pending.review', [$pending->token, 'needs' => 1]) }}">Show only those</a>
                        @endif
                    @else
                        <p class="work-count">Every new row has a category</p>
                    @endif
                    <span class="muted">Choose a category on a row before you import it, or leave "Needs a category": it waits on Home.</span>
                </div>
            </section>
        @endif

        @foreach ($preview->statements as $statement)
            @php
                $account = $statement->account;
                $rows = $statement->rows;
                $added = $statement->rowsWith(RowStatus::ADDED);
                $shown = $onlyNeeds ? array_values(array_filter($added, fn ($r) => array_key_exists($r->line(), $pickers) && $pickers[$r->line()] === null)) : $added;
                $dups = $statement->rowsWith(RowStatus::DUPLICATE_SKIPPED, RowStatus::DUPLICATE_KEPT);
                $bad = $statement->rowsWith(RowStatus::UNREADABLE);
                $early = $statement->rowsWith(RowStatus::BEFORE_OPENING);
                $here = $statement->count(RowStatus::ALREADY);
                $name = $account?->name ?? 'a new account';
            @endphp

            <p class="file-line"><strong>{{ $pending->fileName }}</strong> <span class="muted">· {{ $fromApp ? $preview->formatLabel.' · ' : ($csv ? '' : StatementWords::account($statement->ofxAccount).' · ') }}into {{ $statement->match === StatementPreview::SKIPPED ? 'no account (skipped)' : $name }} · {{ Show::count(count($rows), 'row') }}@if ($statement->startDate !== null && $statement->endDate !== null), {{ Show::shortDay($statement->startDate) }} to {{ Show::shortDay($statement->endDate) }}@endif</span>@if ($csv && ! $fromApp && $columnsChosen === false) <a href="{{ route('imports.pending.columns', $pending->token) }}">Change the columns</a>@endif</p>

            @if ($statement->match === StatementPreview::SKIPPED)
                <section class="panel">
                    <p><span class="status neutral chip">Skipped</span> {{ $statement->error ?? 'You chose to skip this account.' }} None of its {{ Show::count(count($rows), 'row') }} {{ count($rows) === 1 ? 'is' : 'are' }} imported.</p>
                </section>
                @continue
            @endif

            <section class="stat-strip" aria-label="What is in the file{{ $csv ? '' : ' for '.$name }}">
                <div><p>New</p><strong>{{ count($added) }}</strong><small class="stat-note">Will be imported</small></div>
                <div><p>Possible duplicates</p><strong>{{ count($dups) }}</strong><small class="stat-note">{{ count($dups) === 0 ? 'None found' : 'Your choice, below' }}</small></div>
                <div><p>{{ $here > 0 ? 'Already in Keep' : 'Couldn\'t be read' }}</p><strong>{{ $here > 0 ? $here : count($bad) }}</strong><small class="stat-note">Not imported</small></div>
                <div><p>Rows in the file</p><strong>{{ count($rows) }}</strong><small class="stat-note">{{ $csv ? 'After the column names' : 'For this account' }}</small></div>
            </section>

            @if ($dups !== [])
                <section class="panel" aria-labelledby="dup-title-{{ $statement->position }}">
                    <div class="panel-heading"><div><p class="eyebrow">Your choice</p><h2 id="dup-title-{{ $statement->position }}">Possible duplicates ({{ count($dups) }})</h2></div></div>
                    <div class="stack">
                        <p>Each one has the same date, amount and description as a transaction already in {{ $name }}, or as one you deleted. Keep skips them unless you choose to keep one.</p>
                        <div class="dup-list">
                            @foreach ($dups as $dup)
                                @php $choice = old('duplicate.'.$dup->line(), $dup->status === RowStatus::DUPLICATE_KEPT ? 'keep' : 'skip'); @endphp
                                <div class="dup-card">
                                    <div><h3>In this file, row {{ $dup->line() }}</h3><span class="payee">{{ $dup->row->bankText }}</span><span class="meta">{{ Show::day($dup->row->date) }} · {{ $dup->row->amount?->formatSigned() }}</span></div>
                                    <div>
                                        @if ($dup->duplicate !== null)
                                            <h3>Already in {{ $name }}</h3><span class="payee">{{ $dup->duplicate->payee }}</span><span class="meta">{{ Show::day($dup->duplicate->date) }} · {{ $dup->duplicate->amount()->formatSigned() }}@if ($dup->duplicate->import !== null) · imported {{ Show::shortDay($dup->duplicate->import->imported_at) }} from {{ $dup->duplicate->import->file_name }}@else · added by hand @endif</span>
                                        @elseif ($dup->deletion !== null)
                                            <h3>Deleted before</h3><span class="payee">{{ $dup->deletion->bank_text }}</span><span class="meta">{{ Show::day($dup->deletion->date) }} · {{ $dup->deletion->amount()->formatSigned() }} · deleted {{ Show::shortDay($dup->deletion->deleted_at) }}</span>
                                        @else
                                            <h3>Earlier in this file</h3><span class="payee">Row {{ $dup->duplicateLine }}</span><span class="meta">{{ $dup->reason }}</span>
                                        @endif
                                    </div>
                                    <fieldset><legend class="visually-hidden">Row {{ $dup->line() }}: skip or keep</legend>
                                        <label class="choice"><input type="radio" name="duplicate[{{ $dup->line() }}]" value="skip" @checked($choice !== 'keep')><span>Skip it</span></label>
                                        <label class="choice"><input type="radio" name="duplicate[{{ $dup->line() }}]" value="keep" @checked($choice === 'keep')><span>Import anyway</span></label>
                                    </fieldset>
                                </div>
                            @endforeach
                        </div>
                        <p class="muted small">Duplicates are compared with what the bank's file said, not with a payee you renamed.</p>
                    </div>
                </section>
            @endif

            @if ($bad !== [])
                <section class="panel" aria-labelledby="unread-title-{{ $statement->position }}">
                    <div class="panel-heading"><div><p class="eyebrow">Not imported</p><h2 id="unread-title-{{ $statement->position }}">Rows that couldn't be read ({{ count($bad) }})</h2></div></div>
                    <div class="stack">
                        <div class="table-wrap">
                            <table class="stack-table">
                                <caption class="visually-hidden">Rows that couldn't be read, and why</caption>
                                <thead><tr><th scope="col">Row</th><th scope="col">What the file says</th><th scope="col">Why</th></tr></thead>
                                <tbody>
                                    @foreach ($bad as $row)
                                        <tr><td class="nowrap"><strong>Row {{ $row->line() }}</strong></td><td data-label="In the file">{{ StatementWords::raw($row->row->raw, $row->row->date, $row->row->bankText) }}</td><td data-label="Why">{{ $row->reason ?? $row->row->problem }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="muted small">They aren't imported. Add them by hand afterwards, or fix the file and import it again: the rows already imported then show as possible duplicates.</p>
                    </div>
                </section>
            @endif

            @if ($early !== [] || $here > 0)
                <section class="panel" aria-labelledby="skip-title-{{ $statement->position }}">
                    <div class="panel-heading"><div><p class="eyebrow">Not imported</p><h2 id="skip-title-{{ $statement->position }}">Rows Keep already has</h2></div></div>
                    <div class="stack">
                        <ul class="stack-sm">
                            @if ($here > 0)
                                <li>{{ Show::count($here, 'row') }} {{ $here === 1 ? 'has' : 'have' }} a bank id, a date and an amount that are already in Keep: the same {{ $here === 1 ? 'transaction' : 'transactions' }}, skipped. Tick one to import it anyway.</li>
                            @endif
                            @if ($early !== [])
                                <li>{{ Show::count(count($early), 'row') }} {{ count($early) === 1 ? 'is' : 'are' }} on or before {{ $name }}'s opening date ({{ Show::day($account?->opening_date) }}), so the opening balance already holds {{ count($early) === 1 ? 'it' : 'them' }}.</li>
                            @endif
                        </ul>
                        @if ($here > 0)
                            <details class="disclosure" @if ($here <= 5) open @endif>
                                <summary>The {{ Show::count($here, 'row') }} already in Keep</summary>
                                <div class="table-wrap">
                                    <table class="stack-table">
                                        <caption class="visually-hidden">Rows already in Keep, each with Import anyway</caption>
                                        <thead><tr><th scope="col">In this file</th><th scope="col">Already in {{ $name }}</th><th scope="col"><span class="visually-hidden">Import it anyway</span></th></tr></thead>
                                        <tbody>
                                            @foreach ($statement->rowsWith(RowStatus::ALREADY) as $same)
                                                <tr>
                                                    <td><span class="payee">{{ $same->row->bankText }}</span><span class="meta">{{ Show::shortDay($same->row->date) }} · {{ $same->row->amount?->formatSigned() }} · row {{ $same->line() }}</span></td>
                                                    <td data-label="Already in {{ $name }}">@if ($same->duplicate !== null)<span class="payee">{{ $same->duplicate->payee }}</span><span class="meta">{{ Show::shortDay($same->duplicate->date) }} · {{ $same->duplicate->amount()->formatSigned() }}</span>@endif</td>
                                                    <td class="actions-cell"><label class="choice"><input type="checkbox" name="duplicate[{{ $same->line() }}]" value="keep" @checked(old('duplicate.'.$same->line()) === 'keep')><span>Import anyway<span class="visually-hidden">: row {{ $same->line() }}</span></span></label></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @endif
                    </div>
                </section>
            @endif

            <section class="panel" aria-labelledby="new-title-{{ $statement->position }}">
                <div class="panel-heading"><div><p class="eyebrow">Will be imported</p><h2 id="new-title-{{ $statement->position }}">New transactions ({{ count($added) }})</h2></div></div>
                <div class="stack">
                    @if ($added === [])
                        <p class="muted">No new transactions{{ $dups === [] ? '' : ' unless you keep a possible duplicate' }}.</p>
                    @else
                        @php $here = ReviewNotes::counts(array_intersect_key($notes, array_flip(array_map(fn ($r) => $r->line(), $added)))); @endphp
                        @if ($here['rows'] > 0 || $here['suggested'] > 0)
                            <p>@if ($here['rows'] > 0)Rules set {{ Show::list(array_filter([$here['categories'] > 0 ? Show::count($here['categories'], 'category', 'categories') : null, $here['transfers'] > 0 ? Show::count($here['transfers'], 'transfer') : null, $here['names'] > 0 ? Show::count($here['names'], 'name') : null])) }} <span class="status neutral chip">By rule</span>.@endif @if ($here['suggested'] > 0){{ Show::count($here['suggested'], 'transfer is', 'transfers are') }} suggested, not ticked.@endif</p>
                        @endif
                        @if ($onlyNeeds)
                            <p class="muted small">{{ Show::count(count($shown), 'row') }} of {{ count($added) }} shown: those that need a category. The others are imported as the full list shows them.</p>
                        @endif
                        @include('imports.new-rows', ['rows' => array_slice($shown, 0, 10), 'caption' => 'The first new transactions', 'notes' => $notes, 'appCategories' => $appCategories, 'appTransfers' => $appTransfers])
                        @if (count($shown) > 10)
                            <details class="disclosure">
                                <summary>Show the other {{ count($shown) - 10 }}</summary>
                                @include('imports.new-rows', ['rows' => array_slice($shown, 10), 'caption' => 'The other new transactions', 'notes' => $notes, 'appCategories' => $appCategories, 'appTransfers' => $appTransfers])
                            </details>
                        @endif
                        <p class="muted small">Names are tidied from the bank's text, which is always kept. A rule's choice is only a starting point: change anything on the transaction afterwards, and a rule never changes what you set.</p>
                        @if ($showTaxTags)
                            <p class="muted small">“By rule” and “by category” say what added each tag, as “By rule” does for a category. A tag on a row you split afterwards stays on the lines you choose.</p>
                        @endif
                    @endif
                    @if ($statement->balanceBefore !== null && $statement->balanceAfter !== null)
                        <p>Together they change {{ $name }}'s balance by <strong class="amount">{{ $statement->change()->formatSigned() }}</strong>, from {{ $statement->balanceBefore->format() }} to <strong class="amount">{{ $statement->balanceAfter->format() }}</strong>.@if ($dups !== []) A possible duplicate you keep adds to this.@endif</p>
                    @endif
                    @if ($statement->ledger !== null)
                        <p @class(['notice', $statement->ledger->agrees === false ? 'warning' : 'info'])><strong>The bank's balance</strong>{{ $statement->ledger->message }}</p>
                    @endif
                </div>
            </section>
        @endforeach

        <section class="panel stack" aria-label="Import">
            <p>{{ Show::count($new, 'new transaction') }} will be imported.@if ($duplicates > 0) {{ Show::count($duplicates, 'possible duplicate') }} will be skipped unless you chose to keep {{ $duplicates === 1 ? 'it' : 'them' }}.@endif @if ($unreadable > 0) {{ Show::count($unreadable, 'row') }} can't be imported.@endif</p>
            <div class="form-actions">
                <button type="submit" class="button primary">Import {{ Show::count($new, 'transaction') }}</button>
                @if ($fromApp)
                    <a class="button secondary" href="{{ route('imports.pending.categories', $pending->token) }}">Back to the categories</a>
                @elseif ($csv)
                    <a class="button secondary" href="{{ route('imports.pending.columns', $pending->token) }}">Back to the columns</a>
                @else
                    <a class="button secondary" href="{{ route('imports.pending.accounts', $pending->token) }}">Back to the accounts</a>
                @endif
            </div>
        </section>
    </form>

    <form method="post" action="{{ route('imports.pending.cancel', $pending->token) }}">
        @csrf
        @method('DELETE')
        <button type="submit" class="button secondary small">Cancel this import</button>
    </form>
@endsection

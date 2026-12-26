@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Imports\StatementPreview')
@use('App\Imports\StatementWords')
@use('App\Imports\RowStatus')

@section('title', 'Match the accounts')
@section('heading', 'Match the accounts')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), 'Import a statement' => null]" />
@endsection

@section('content')
    @include('imports.steps', ['at' => 2, 'second' => 'Match the accounts'])

    @php
        $count = count($preview->statements);
        $starts = array_filter(array_map(fn ($s) => $s->startDate, $preview->statements));
        $ends = array_filter(array_map(fn ($s) => $s->endDate, $preview->statements));
        $institutionId = collect($preview->statements)->map(fn ($s) => $s->ofxAccount?->institutionId)->filter()->first();
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="file-line"><strong>{{ $pending->fileName }}</strong> <span class="muted">{{ $preview->formatLabel }}@if ($preview->institution !== null), from {{ $preview->institution }}@endif{{ '' }}@if ($institutionId !== null), institution id {{ $institutionId }}@endif, {{ Show::count($count, 'account') }}@if ($starts !== [] && $ends !== []), {{ Show::shortDay(min($starts)) }} to {{ Show::shortDay(max($ends)) }}@endif</span></p>

        @foreach ($preview->notes as $note)
            <p class="muted small">{{ $note }}</p>
        @endforeach

        <form class="stack-lg" method="post" action="{{ route('imports.pending.accounts.store', $pending->token) }}" novalidate>
            @csrf

            @foreach ($preview->statements as $statement)
                @php
                    $position = $statement->position;
                    $chosen = $pending->choices['accounts'][$position] ?? null;
                    $matched = in_array($statement->match, [StatementPreview::REMEMBERED, StatementPreview::CHOSEN, StatementPreview::CSV], true) && $statement->account !== null;
                    $remember = $pending->choices['remember_ids'][$position] ?? true;
                    $newDetails = $pending->choices['new_accounts'][$position] ?? [];
                    $rows = count($statement->rows);
                    $already = $statement->count(RowStatus::ALREADY);
                    $selectedValue = (string) old("account.{$position}", match (true) {
                        $chosen !== null => (string) $chosen,
                        $statement->match === StatementPreview::CHOSEN && $statement->account !== null => (string) $statement->account->id,
                        $statement->match === StatementPreview::UNMATCHED => (string) ($statement->suggestion?->id ?? ''),
                        default => '',
                    });
                @endphp
                <section class="panel" aria-labelledby="ofx-{{ $position }}">
                    <div class="panel-heading"><div>
                        <p class="eyebrow">{{ StatementWords::account($statement->ofxAccount) }}</p>
                        <h2 id="ofx-{{ $position }}">
                            @if ($statement->match === StatementPreview::NEW && $statement->account !== null)
                                A new account: {{ $statement->account->name }}
                            @elseif ($statement->match === StatementPreview::SKIPPED)
                                Skipped
                            @elseif ($matched)
                                {{ $statement->account->name }}
                            @else
                                Choose the account for this one
                            @endif
                        </h2>
                    </div></div>
                    <div class="stack">
                        @if ($statement->error !== null)
                            <p><span class="status danger chip off">Can't be imported</span> {{ $statement->error }}</p>
                        @elseif ($statement->match === StatementPreview::REMEMBERED)
                            <p><span class="status success chip ok">Matched</span> by the bank's ids ({{ StatementWords::ids($statement->ofxAccount) }})@if (isset($remembered[$statement->ofxAccount->key()])), remembered on {{ Show::day($remembered[$statement->ofxAccount->key()]) }}@endif.</p>
                        @elseif ($statement->match === StatementPreview::CHOSEN)
                            <p><span class="status success chip ok">Chosen</span> for this import ({{ StatementWords::ids($statement->ofxAccount) }}).</p>
                        @elseif ($statement->match === StatementPreview::NEW)
                            <p><span class="status success chip ok">New</span> Keep adds {{ $statement->account->name }} ({{ $statement->account->kind->label() }}) from this file, opened on {{ Show::day($statement->account->opening_date) }} with {{ $statement->account->openingBalance()->format() }}, so its balance agrees with the bank's.</p>
                        @elseif ($statement->match === StatementPreview::SKIPPED)
                            <p><span class="status neutral chip">Skipped</span> None of its rows are imported.</p>
                        @else
                            <p><span class="status warning chip warn">Not matched yet</span> No account in Keep has these bank ids ({{ StatementWords::ids($statement->ofxAccount) }}). Choose the account once, and Keep remembers it.</p>
                        @endif

                        <dl class="facts">
                            <dt>In the file</dt>
                            <dd>{{ Show::count($rows, 'transaction') }}@if ($statement->startDate !== null && $statement->endDate !== null), {{ Show::shortDay($statement->startDate) }} to {{ Show::shortDay($statement->endDate) }}@endif.@if ($already > 0) {{ $already }} of them {{ $already === 1 ? 'is' : 'are' }} already in Keep, with the same bank ids, and will be skipped.@endif</dd>
                            @if ($statement->ledger !== null)
                                <dt>Balances</dt><dd>{{ $statement->ledger->message }}</dd>
                            @elseif ($statement->ledgerBalance !== null && $statement->ledgerDate !== null)
                                <dt>Balances</dt><dd>The bank says {{ $statement->ledgerBalance->format() }} on {{ Show::shortDay($statement->ledgerDate) }}.</dd>
                            @endif
                        </dl>

                        @if ($statement->error === null)
                            @php
                                $settled = $matched || in_array($statement->match, [StatementPreview::NEW, StatementPreview::SKIPPED], true);
                                $choice = ['position' => $position, 'statement' => $statement, 'accounts' => $accounts, 'kinds' => $kinds, 'selected' => $selectedValue, 'matched' => $settled, 'newDetails' => $newDetails, 'remember' => $remember];
                            @endphp
                            @if ($settled)
                                <details class="disclosure">
                                    <summary>{{ $matched ? 'This isn\'t '.$statement->account->name : 'Choose another way' }}</summary>
                                    @include('imports.account-choice', $choice)
                                </details>
                            @else
                                @include('imports.account-choice', $choice)
                            @endif
                        @endif
                    </div>
                </section>
            @endforeach

            <div class="form-actions">
                <button type="submit" class="button primary">Continue to review</button>
                <a class="button secondary" href="{{ route('imports.create') }}">Back</a>
            </div>
        </form>

        <form method="post" action="{{ route('imports.pending.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
@endsection

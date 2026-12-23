@extends('anvil-ui::layouts.app')

{{--
    One document (Keep 0.6, plan section B; mockup document-cant-open): its details, "Open",
    the notice when its file can't be opened with this install's key (nothing is sent then),
    adding its file (a row copied from last year, or a file again), changing its details, what
    it supports (tags and the year's tagged transactions; payments and gifts point at it from
    their own forms), removing it, and its history.
      document, year, vaultLocked (Keep 0.7: its file waits for the documents passphrase), canOpen (null: no file, or locked), stopsBackups (its file no longer matches its checksum), supports, kinds, tags, linkedTags, items,
      linkedTransactions, adder, history, tooLarge, choices
--}}

@use('App\Support\Show')

@section('title', $document->title)
@section('heading', 'Taxes')

@php
    $fileError = $errors->first('file') ?: $tooLarge;
@endphp

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg narrow">
        @include('partials.status')
        @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['file' => 'doc-file', 'title' => 'field-title', 'kind' => 'e-kind', 'year' => 'e-year']])

        @if ($canOpen === false)
            <div class="notice danger" role="alert" data-cant-open><strong>This document can't be opened.</strong> {{ App\Vault\VaultException::CANT_OPEN }}@if ($stopsBackups ?? false) <span data-stops-backups>Its file no longer matches its checksum, so backups and exports stop until it is removed or its file is added again.</span>@endif</div>
        @endif
        @if ($vaultLocked && $canOpen === null)
            @can('open-vault-files')
            <p class="notice info" role="note" data-vault-is-locked>This document opens after the vault is unlocked. <a href="{{ route('taxes.documents', ['year' => $year, 'after' => 'document-'.$document->id]) }}">Unlock the vault</a></p>
            @endcan
        @endif
        @if ($document->removed_at !== null)
            <p class="notice warning" role="note">This document is under “Removed” since {{ Show::moment($document->removed_at) }}. It goes for good, with its file, after {{ Show::shortDay($document->removed_at->addDays(App\Models\TaxDocument::KEEP_REMOVED_DAYS)) }}.</p>
        @endif

        <section class="panel stack" aria-labelledby="dd">
            <div class="panel-heading"><div><p class="eyebrow">Document</p><h2 id="dd">{{ $document->title }}</h2></div></div>
            <dl class="facts">
                <dt>Kind</dt><dd>{{ $document->kindLabel() }}</dd>
                <dt>From</dt><dd>{{ $document->from_name ?? 'Not given' }}</dd>
                <dt>Received</dt><dd>{{ $document->received_on === null ? 'Not given' : Show::day($document->received_on) }}</dd>
                <dt>Tax year</dt><dd>{{ $document->tax_year }}</dd>
                @if ($document->note !== null)
                    <dt>Note</dt><dd>{{ $document->note }}</dd>
                @endif
                <dt>File</dt>
                <dd>
                    @if ($document->storedFile !== null)
                        {{ $document->typeLabel() }}, {{ $document->storedFile->size() }}; SHA-256 when added <code>{{ substr($document->storedFile->plain_sha256, 0, 16) }}…</code>
                    @else
                        Expected, no file yet
                    @endif
                </dd>
                @if ($adder !== null)
                    <dt>Added by</dt><dd>{{ $adder }}, {{ Show::moment($document->created_at) }}</dd>
                @endif
                <dt>Supports</dt><dd>{{ $supports === [] ? 'Nothing linked' : implode('; ', $supports) }}</dd>
            </dl>
            <div class="cluster">
                @if ($canOpen === true)
                    @can('open-vault-files')
                    <a class="button primary" href="{{ route('taxes.documents.open', $document) }}">Open<span class="visually-hidden"> {{ $document->title }}</span></a>
                    @endcan
                @elseif ($canOpen === false)
                    @can('manage-backups')
                    <a class="button secondary" href="{{ route('backups.show') }}">Restore a backup</a>
                    @endcan
                @endif
                @if ($document->removed_at === null)
                    @can('change-household')
                    <form method="post" action="{{ route('taxes.documents.remove', $document) }}">
                        @csrf
                        <button type="submit" class="button secondary">Remove the document</button>
                    </form>
                    @endcan
                @else
                    @can('change-household')
                    <form method="post" action="{{ route('taxes.documents.restore', $document) }}">
                        @csrf
                        <button type="submit" class="button secondary">Bring it back</button>
                    </form>
                    @endcan
                @endif
                <a href="{{ route('taxes.documents', ['year' => $document->tax_year]) }}">Back to the documents</a>
            </div>
            @can('change-household')<p class="muted small">Removing moves it to “Removed” for 30 days; a backup's copy is not touched.</p>@endcan
        </section>

        @if ($document->storedFile === null || $canOpen === false)
            @can('change-household')
            <section class="panel stack" aria-labelledby="file">
                <div class="panel-heading"><div><p class="eyebrow">{{ $document->storedFile === null ? 'Expected' : 'Can\'t be opened' }}</p><h2 id="file" tabindex="-1">{{ $document->storedFile === null ? 'Add its file' : 'Add its file again' }}</h2></div></div>
                <form method="post" action="{{ route('taxes.documents.file', $document) }}" enctype="multipart/form-data" class="stack attach-form" novalidate>
                    @csrf
                    @if ($fileError !== null)
                        <div class="notice danger error" role="alert" id="doc-file-error"><strong>{{ $fileError }}</strong></div>
                    @endif
                    <div class="field">
                        <label for="doc-file">File</label>
                        <input id="doc-file" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" aria-describedby="{{ $fileError !== null ? 'doc-file-error ' : '' }}doc-file-help" @if ($fileError !== null) aria-invalid="true" @endif>
                        <p class="help" id="doc-file-help">PDF, JPEG, PNG or WebP, up to 10 MB. The type is read from the file itself, not its name. Photos are re-encoded, which drops hidden data such as where a phone took them.</p>
                    </div>
                    <div class="form-actions"><button type="submit" class="button primary">Add the file</button></div>
                </form>
            </section>
            @endcan
        @endif

        @can('change-household')
        <section class="panel stack" aria-labelledby="edit">
            <div class="panel-heading"><div><h2 id="edit">Change its details</h2></div></div>
            <form class="stack-lg" method="post" action="{{ route('taxes.documents.update', $document) }}" novalidate>
                @csrf
                @method('PUT')
                <x-anvil-ui::field name="title" label="Title" :value="old('title', $document->title)" maxlength="255" autocomplete="off" required />
                <div class="form-grid">
                    <div class="field">
                        <label for="e-kind">Kind</label>
                        <select id="e-kind" name="kind">
                            @foreach ($kinds as $value => $label)
                                <option value="{{ $value }}" @selected(old('kind', $document->kind) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="e-year">Tax year</label>
                        <select id="e-year" name="year">
                            @foreach ($choices as $choice)
                                <option value="{{ $choice }}" @selected((int) old('year', $document->tax_year) === $choice)>{{ $choice }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-anvil-ui::field name="from" label="From" :value="old('from', (string) $document->from_name)" optional maxlength="255" autocomplete="off" />
                    <x-anvil-ui::field name="received_on" label="Received on" type="date" :value="old('received_on', $document->received_on?->format('Y-m-d') ?? '')" />
                </div>
                <x-anvil-ui::field name="note" label="Note" :value="old('note', (string) $document->note)" optional maxlength="2000" autocomplete="off" />
                <div class="form-actions"><button type="submit" class="button primary">Save changes</button></div>
            </form>
        </section>
        @endcan

        @can('change-household')
        <section class="panel stack" aria-labelledby="supports">
            <div class="panel-heading"><div><h2 id="supports" tabindex="-1">What it supports</h2><p class="muted small">A payment or a gift not in money names its document on its own form.</p></div></div>
            <form class="stack" method="post" action="{{ route('taxes.documents.links', $document) }}" novalidate>
                @csrf
                @method('PUT')
                @if ($tags->isNotEmpty())
                    <fieldset class="stack-sm">
                        <legend>Tags</legend>
                        @foreach ($tags as $tag)
                            <label class="choice"><input type="checkbox" name="tags[]" value="{{ $tag->id }}" @checked(in_array($tag->id, $linkedTags, true))><span>{{ $tag->name }}</span></label>
                        @endforeach
                    </fieldset>
                @endif
                <details class="disclosure" @if ($linkedTransactions !== []) open @endif>
                    <summary>Tagged transactions counted in {{ $document->tax_year }} ({{ $items->count() }})</summary>
                    @if ($items->isEmpty())
                        <p class="muted">No tagged transaction counts in {{ $document->tax_year }}.</p>
                    @else
                        <fieldset class="choice-list">
                            <legend class="visually-hidden">Tagged transactions counted in {{ $document->tax_year }}</legend>
                            @foreach ($items as $item)
                                <label class="choice"><input type="checkbox" name="transactions[]" value="{{ $item->transaction_id }}" @checked(in_array((int) $item->transaction_id, $linkedTransactions, true))><span>{{ Show::shortDay($item->date) }}, {{ $item->payee }}, <span class="amount">{{ App\Money\Money::ofMinor(-(int) $item->amount_minor)->format() }}</span></span></label>
                            @endforeach
                        </fieldset>
                    @endif
                </details>
                <div class="form-actions"><button type="submit" class="button secondary">Save what it supports</button></div>
            </form>
        </section>
        @endcan

        @include('investments.history', ['history' => $history, 'what' => 'this document'])
    </div>
@endsection

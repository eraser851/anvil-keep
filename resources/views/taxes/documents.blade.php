@extends('anvil-ui::layouts.app')

{{--
    Taxes › Documents, the vault (Keep 0.6, plan section B, Z7 and Z8; mockups documents,
    documents-empty, documents-first, documents-too-large, documents-wrong-type): a tax year's
    documents, each with its kind, who sent it, when it came, its type and size, its note and
    what it supports, "Open" and "Details"; rows copied from last year waiting for their file;
    the add form, its refusals tied to the file field; what the encryption does and doesn't;
    "Removed" (30 days); "Download all documents"; the upgrade of older attachments while it runs;
    the documents and attachments whose file can't be opened (missing, damaged, or not opening with
    this install's key: App\Vault\FileProblems), each marked and linked, and "Check the files".
      year, years, documents, supports, removed, withFiles, first, adding, lastYear, tooLarge,
      pending, locked, restoredWithoutKey, kinds, problems, marks, lastCheck
    From Keep 0.7 (mockups documents-locked, documents-unlock-wrong), with a documents passphrase on and the
    vault not unlocked in this session, whoever may open files gets the box to unlock it first and the
    documents as a list with their files locked; everything else, adding one too, is as it was.
      passphrase  "off", "locked" or "unlocked" ("locked" for a viewer too, who is asked for nothing)
      after, why  App\Http\LockedPage: what was asked for, and the sentence about it
      wait        seconds until another try is taken
--}}

@use('App\Support\Show')

@section('title', 'Documents for '.$year)
@section('heading', 'Taxes')

@php
    $fileError = $errors->first('file') ?: $tooLarge;
    $count = $documents->count();
    $expected = $documents->where('expected', true)->count();
    $toUnlock = $passphrase === 'locked' && Gate::allows('open-vault-files');
@endphp

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')
        @if ($toUnlock && $why !== null)
            <p class="notice info" role="note" data-vault-why>{{ $why }}</p>
        @endif
        @if ($errors->has('passphrase'))
            @include('passphrase.problems', ['labels' => ['passphrase' => 'Documents passphrase']])
        @elseif ($fileError !== null && count($errors->all()) <= 1)
            <div class="notice danger" role="alert"><strong>There is a problem.</strong><ul><li><a href="#add-file">File: {{ $fileError }}</a></li></ul></div>
        @else
            @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['form' => null, 'file' => 'add-file', 'title' => 'add-title-field', 'kind' => 'add-kind', 'from' => 'add-from', 'received_on' => 'add-received', 'year' => 'add-year']])
        @endif

        @if ($pending['files'] > 0)
            <p class="notice info" role="status" data-vault-upgrade>Encrypting the files attached to transactions before the vault: {{ Show::count($pending['files'], 'file') }} left. Keep carries on by itself; each file is checked before its plain copy is removed, so nothing is lost if it stops.</p>
        @endif
        @if ($locked)
            <div class="notice warning" role="note" data-vault-locked>
                <strong>Some documents can't be opened with this install's key.</strong>
                @if ($restoredWithoutKey !== null)
                    They came with a backup or export that didn't carry the key that opens them (restored {{ Show::moment($restoredWithoutKey->happened_at) }}). Restore a backup made by the install they came from, or remove them.
                @else
                    They may have come from another install. Restore the backup they came with, or remove them.
                @endif
            </div>
        @endif

        @if ($problems !== [])
            @php $damaged = collect($problems)->where('problem', App\Vault\FileProblems::DAMAGED)->count(); @endphp
            <div class="notice warning stack-sm" role="alert" data-vault-problems>
                <strong>{{ Show::count(count($problems), 'document or attachment', 'documents or attachments') }} can't be opened.</strong>
                @if ($damaged > 0)
                    <p>Backups and exports stop while a file no longer matches its checksum: remove {{ $damaged === 1 ? 'it' : 'each' }}, or add {{ $damaged === 1 ? 'its' : 'each one\'s' }} file again, and they work again.</p>
                @endif
                <ul>
                    @foreach ($problems as $p)
                        <li data-problem="{{ $p['problem'] }}"><a href="{{ $p['url'] }}">{{ $p['label'] }}</a>: {{ $p['says'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($toUnlock)
            @include('taxes.unlock')
        @endif

        @if ($first)
            @include('taxes.encryption', ['first' => true])
        @endif

        @include('taxes.year-pick', ['route' => 'taxes.documents', 'id' => 'd-year'])

        @if ($count === 0 && ! $adding)
            <x-empty-state illustration="imports" title="No documents for {{ $year }}">
                Keep papers for a tax year here: wage statements, brokerage statements, receipts, letters.
                <x-slot:actions>
                    @can('change-household')
                    <a class="button primary" href="{{ route('taxes.documents', ['year' => $year, 'add' => 1]) }}#add">Add a document</a>
                    @endcan
                    @if ($lastYear > 0)
                        @can('change-household')
                        <form method="post" action="{{ route('taxes.documents.copy') }}">
                            @csrf
                            <input type="hidden" name="year" value="{{ $year }}">
                            <button type="submit" class="button secondary">Copy last year's list</button>
                        </form>
                        @endcan
                    @endif
                </x-slot:actions>
            </x-empty-state>
            @if ($lastYear > 0 && Gate::allows('change-household'))
                <p class="muted small">“Copy last year's list” makes {{ $year - 1 }}'s {{ Show::count($lastYear, 'document') }} into rows expected for {{ $year }} (title, kind and from, no file), ticked off when a file arrives. Keep never says which documents you should have.</p>
            @endif
        @endif

        @if ($count > 0 && $toUnlock)
            @include('taxes.locked-list')
        @elseif ($count > 0)
            <section class="panel stack" aria-labelledby="vault">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">{{ Show::count($count, 'document') }}@if ($expected > 0), {{ $expected }} expected with no file yet @endif</p>
                        <h2 id="vault">The vault</h2>
                        <p class="muted small">Encrypted in the data folder; {{ Gate::allows('open-vault-files') ? 'opened only for you, '.($passphrase === 'off' ? 'signed in' : 'while the vault is unlocked') : 'a viewer sees what is here and can\'t open it' }}. <a href="#enc">What the encryption does, and doesn't</a>.</p>
                        @can('open-vault-files')
                        <p class="muted small" id="check-help">“Check the files” reads every document and attachment in the data folder, as a backup would, and lists any that can't be opened. @if ($lastCheck !== null)Last checked {{ Show::moment($lastCheck->happened_at) }}.@else Not checked yet.@endif</p>
                        @endcan
                    </div>
                    <div class="cluster">
                        @if ($withFiles > 0)
                            @can('open-vault-files')
                            <a class="button secondary" href="{{ route('taxes.documents.download', ['year' => $year]) }}">Download all documents for {{ $year }}</a>
                            @endcan
                        @endif
                        @can('open-vault-files')
                        <form method="post" action="{{ route('taxes.documents.check') }}">
                            @csrf
                            <input type="hidden" name="year" value="{{ $year }}">
                            <button type="submit" class="button secondary" aria-describedby="check-help">Check the files</button>
                        </form>
                        @if ($passphrase === 'unlocked')
                            @include('passphrase.lock-button')
                        @endif
                        @endcan
                    </div>
                </div>
                <ul class="attach-list doc-list" data-documents>
                    @foreach ($documents as $document)
                        <li data-document="{{ $document->id }}">
                            <svg class="file-icon" viewBox="0 0 44 44" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="M12 5h14l8 8v26H12z"></path><path d="M26 5v8h8"></path><path d="M17 22h12M17 27h12M17 32h8"></path></svg>
                            <span>
                                <span class="file-name">{{ $document->title }}</span>
                                @if (isset($marks[$document->id]))
                                    <span class="status danger chip off" data-cant-open>Can't be opened</span>
                                    <span class="file-meta">{{ App\Vault\FileProblems::SAYS[$marks[$document->id]] }}</span>
                                @endif
                                <span class="file-meta">{{ $document->kindLabel() }}@if ($document->from_name !== null) · from {{ $document->from_name }}@endif @if ($document->received_on !== null) · received {{ Show::shortDay($document->received_on) }}@endif @if ($document->hasFile()) · {{ $document->typeLabel() }} · {{ $document->storedFile?->size() }}@else · <span class="chip" data-expected>Expected, no file yet</span>@endif</span>
                                @if ($document->note !== null)
                                    <span class="file-meta">Note: {{ $document->note }}</span>
                                @endif
                                @if (($supports[$document->id] ?? []) !== [])
                                    <span class="file-meta">Supports: {{ implode('; ', $supports[$document->id]) }}</span>
                                @endif
                            </span>
                            <span class="cluster">
                                @if ($document->hasFile())
                                    @can('open-vault-files')
                                    <a class="button secondary" href="{{ route('taxes.documents.open', $document) }}">Open<span class="visually-hidden"> {{ $document->title }}</span></a>
                                    @endcan
                                @else
                                    @can('change-household')
                                    <a class="button secondary" href="{{ route('taxes.documents.show', $document) }}#file">Add the file<span class="visually-hidden"> of {{ $document->title }}</span></a>
                                    @endcan
                                @endif
                                <a class="button secondary" href="{{ route('taxes.documents.show', $document) }}">Details<span class="visually-hidden"> of {{ $document->title }}</span></a>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($passphrase === 'unlocked' && $count === 0)
            <section class="panel stack" aria-labelledby="d-unlocked">
                <div class="panel-heading"><div><h2 id="d-unlocked">The vault is unlocked</h2></div></div>
                @include('passphrase.lock-button')
            </section>
        @endif

        @if ($adding || $count > 0)
            @can('change-household')
            <section class="panel stack" aria-labelledby="add" id="add-panel">
                <div class="panel-heading"><div><p class="eyebrow">Tax year {{ $year }}</p><h2 id="add" tabindex="-1">Add a document</h2></div></div>
                <form method="post" action="{{ route('taxes.documents.store') }}" enctype="multipart/form-data" class="stack attach-form" novalidate>
                    @csrf
                    <input type="hidden" name="year" value="{{ $year }}">
                    <div class="form-grid">
                        <div class="field">
                            <label for="add-title-field">Title</label>
                            <input id="add-title-field" name="title" type="text" value="{{ old('title') }}" maxlength="255" autocomplete="off" @error('title') aria-invalid="true" aria-describedby="add-title-error" @enderror>
                            @error('title')<p class="error" id="add-title-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="add-kind">Kind</label>
                            <select id="add-kind" name="kind" @error('kind') aria-invalid="true" aria-describedby="add-kind-error" @enderror>
                                @foreach ($kinds as $value => $label)
                                    <option value="{{ $value }}" @selected(old('kind', 'wage_statement') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('kind')<p class="error" id="add-kind-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="add-from">From <span class="optional">(optional)</span></label>
                            <input id="add-from" name="from" type="text" value="{{ old('from') }}" maxlength="255" autocomplete="off">
                        </div>
                        <div class="field">
                            <label for="add-received">Received on</label>
                            <input id="add-received" name="received_on" type="date" value="{{ old('received_on') }}" @error('received_on') aria-invalid="true" aria-describedby="add-received-error" @enderror>
                            @error('received_on')<p class="error" id="add-received-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div class="field">
                        <label for="add-note">Note <span class="optional">(optional)</span></label>
                        <input id="add-note" name="note" type="text" value="{{ old('note') }}" maxlength="2000" autocomplete="off">
                    </div>
                    @if ($fileError !== null)
                        <div class="notice danger error" role="alert" id="add-file-error"><strong>{{ $fileError }}</strong></div>
                    @endif
                    <div class="field">
                        <label for="add-file">File</label>
                        <input id="add-file" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" aria-describedby="{{ $fileError !== null ? 'add-file-error ' : '' }}add-file-help" @if ($fileError !== null) aria-invalid="true" @endif>
                        <p class="help" id="add-file-help">PDF, JPEG, PNG or WebP, up to 10 MB. The type is read from the file itself, not its name. Photos are re-encoded, which drops hidden data such as where a phone took them.@if ($toUnlock) It opens after the vault is unlocked.@endif</p>
                    </div>
                    <div class="form-actions"><button type="submit" class="button primary">Add the document</button></div>
                </form>
            </section>
            @endcan
        @endif

        @if ($removed->isNotEmpty())
            <section class="panel stack" aria-labelledby="removed">
                <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($removed->count(), 'document') }}</p><h2 id="removed">Removed</h2><p class="muted small">Each goes with its file 30 days after it was removed. Until then {{ Gate::allows('change-household') ? 'you can bring it back' : 'it can be brought back' }}.</p></div></div>
                <ul class="attach-list doc-list">
                    @foreach ($removed as $document)
                        <li>
                            <svg class="file-icon" viewBox="0 0 44 44" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="M12 5h14l8 8v26H12z"></path><path d="M26 5v8h8"></path></svg>
                            <span>
                                <span class="file-name">{{ $document->title }}</span>
                                <span class="file-meta">{{ $document->kindLabel() }} · removed {{ Show::moment($document->removed_at) }}; goes for good after {{ Show::shortDay($document->removed_at->addDays(App\Models\TaxDocument::KEEP_REMOVED_DAYS)) }}</span>
                            </span>
                            <span class="cluster">
                                @can('change-household')
                                <form method="post" action="{{ route('taxes.documents.restore', $document) }}">
                                    @csrf
                                    <button type="submit" class="button secondary">Bring back<span class="visually-hidden"> {{ $document->title }}</span></button>
                                </form>
                                @endcan
                                <x-change-link class="attach-remove" href="{{ route('taxes.documents.delete', $document) }}">Remove now<span class="visually-hidden"> {{ $document->title }}</span></x-change-link>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if (! $first)
            @include('taxes.encryption')
        @endif
    </div>
@endsection

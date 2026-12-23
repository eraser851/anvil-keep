{{--
    A transaction's files (Keep 0.4, X15; mockups XM34 to XM37): the list with each file's
    type, size and when it was added, Open (a picture) or Download (a PDF) and Remove, then
    the plain file field. A refusal (wrong type, too large, too many) is a notice inside the
    form, tied to the field.
      transaction   with its attachments loaded
      adders        user id => name, for "added by"
      vaultLocked   the documents passphrase is on and the vault not unlocked (Keep 0.7)
      readOnly      a viewer: the list alone, with nothing to open, remove or attach (Keep 0.7, H5)
      tooLarge      the request was refused for its size before anything ran (bootstrap/app.php)
--}}

@use('App\Attachments\AttachmentService')
@use('App\Support\Show')

@php
    $files = $transaction->attachments;
    $count = $files->count();
    $error = $errors->first('file') ?: ($tooLarge ? 'The file is larger than 10 MB. The most for one file is 10 MB. Nothing was added.' : null);
    // The first sentence in bold, as the sheets have it ("receipt.pdf isn't a PDF.").
    $parts = $error === null ? [] : preg_split('/(?<=[.!?])\s+/u', $error, 2);
@endphp

<section class="panel" aria-labelledby="files">
    <div class="panel-heading"><div><p class="eyebrow">Attachments</p><h2 id="files" tabindex="-1">{{ $count === 0 ? 'No files yet' : Show::count($count, 'file') }}</h2>@if ($count > 0)<p class="muted small">Stored once per file however often it is attached, encrypted in the data folder, and carried by backups and exports as stored.</p>@endif</div></div>

    @if ($count === 0)
        <p class="muted">No files.</p>
    @else
        <ul class="attach-list">
            @foreach ($files as $file)
                <li>
                    <svg class="file-icon" viewBox="0 0 44 44" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="M12 5h14l8 8v26H12z"></path><path d="M26 5v8h8"></path><path d="M17 22h12M17 27h12M17 32h8"></path></svg>
                    <span>
                        <span class="file-name">{{ $file->original_name }}</span>
                        <span class="file-meta">{{ $file->typeLabel() }} · {{ $file->size() }} · added {{ Show::relativeDay($file->created_at) }}@if ($file->added_by !== null && isset($adders[$file->added_by])) by {{ $adders[$file->added_by] }}@endif</span>
                        <span class="file-meta">{{ $file->isImage() ? 'Drawn again when added, so hidden data such as where a phone took it is not kept.' : 'Kept as it is. A PDF is always downloaded, never shown in the page.' }}</span>
                        @if ($vaultLocked && ! $readOnly)
                            <span class="file-meta" data-opens-after>Opens after the vault is unlocked</span>
                        @endif
                    </span>
                    @unless ($readOnly)
                    <span class="cluster">
                        <a class="button secondary" href="{{ route('transactions.attachments.show', [$transaction, $file]) }}">{{ $file->isImage() ? 'Open' : 'Download' }}<span class="visually-hidden"> {{ $file->original_name }}</span></a>
                        <a class="attach-remove" href="{{ route('transactions.attachments.remove', [$transaction, $file]) }}">Remove<span class="visually-hidden"> {{ $file->original_name }}</span></a>
                    </span>
                    @endunless
                </li>
            @endforeach
        </ul>
    @endif

    @if ($vaultLocked && ! $readOnly && $count > 0)
        <p class="muted small"><a href="{{ route('taxes.documents', ['after' => 'transaction-'.$transaction->id]) }}">Unlock the vault</a> to open {{ $count === 1 ? 'it' : 'them' }}.</p>
    @endif
    @if ($readOnly)
        @if ($count > 0)
            <p class="muted small">A viewer can see that a file is here, but not open it.</p>
        @endif
    @else
    <form method="post" action="{{ route('transactions.attachments.store', $transaction) }}" enctype="multipart/form-data" class="stack attach-form" novalidate>
        @csrf
        @if ($error !== null)
            <div class="notice danger error" role="alert" id="att-error"><strong>{{ $parts[0] }}</strong> {{ $parts[1] ?? '' }}</div>
        @endif
        <div class="field">
            <label for="att">Attach a file</label>
            <input id="att" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" aria-describedby="{{ $error !== null ? 'att-error ' : '' }}att-help" @if ($error !== null) aria-invalid="true" @endif>
            <p class="help" id="att-help">PDF, JPEG, PNG or WebP; up to 10 MB each and {{ AttachmentService::MAX_PER_TRANSACTION }} per transaction. The type is read from the file itself, not its name. Photos are drawn again, which drops hidden data such as where a phone took them.</p>
        </div>
        <div class="form-actions"><button type="submit" class="button secondary">Attach</button></div>
    </form>
    @endif
</section>

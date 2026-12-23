{{--
    A tax year's documents while the vault is locked (Keep 0.7, mockup documents-locked): what each is, and that
    its file waits for the passphrase. A title leads to the document's page, where its details still change.
      year, documents, marks (document id => App\Vault\FileProblems, found without opening anything)
--}}

@use('App\Support\Show')
@use('App\Vault\FileProblems')

<section class="panel stack" aria-labelledby="d-list">
    <div class="panel-heading"><div><p class="eyebrow">{{ Show::count($documents->count(), 'document') }}</p><h2 id="d-list">Documents for {{ $year }}</h2><p class="muted small">Titles stay readable while the vault is locked; the files don't.</p></div></div>
    @if ($documents->isEmpty())
        <p class="muted">No documents for {{ $year }}.</p>
    @else
        <div class="table-wrap" role="region" aria-labelledby="d-cap" tabindex="0">
            <table class="txn-table stack-table" data-documents>
                <caption id="d-cap" class="visually-hidden">The documents for tax year {{ $year }}; their files open after unlocking</caption>
                <thead><tr><th scope="col">Document</th><th scope="col">Received</th><th scope="col">Size</th><th scope="col">File</th></tr></thead>
                <tbody>
                    @foreach ($documents as $document)
                        <tr data-document="{{ $document->id }}">
                            <th scope="row"><span class="payee"><a href="{{ route('taxes.documents.show', $document) }}">{{ $document->title }}</a></span><span class="label-note">{{ $document->kindLabel() }}@if ($document->from_name !== null), from {{ $document->from_name }}@endif</span></th>
                            <td data-label="Received">@if ($document->received_on !== null)<time datetime="{{ Show::iso($document->received_on) }}">{{ Show::shortDay($document->received_on) }}</time>@else Not given @endif</td>
                            <td data-label="Size">{{ $document->storedFile?->size() ?? 'None' }}</td>
                            <td data-label="File">
                                @if (! $document->hasFile())
                                    <span>Expected, no file yet</span>
                                @elseif (isset($marks[$document->id]))
                                    <span class="status danger" data-cant-open>Can't be opened</span><span class="label-note">{{ FileProblems::SAYS[$marks[$document->id]] }}</span>
                                @else
                                    <span class="locked-file">{{ Anvil\Ui\Icon::svg('lock') }}<span>Locked</span></span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

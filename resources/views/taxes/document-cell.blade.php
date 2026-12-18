{{--
    The Document cell of a gift (Keep 0.6, plan section D; mockup charitable): each document in
    the vault linked to the gift, or the neutral mark "No document in the vault" (a mark, not a
    warning).
      row  the gift's row from App\Taxes\PackageData (documents, document_ids), or null
--}}
<td data-label="Document">
    @if ($row === null || $row['document_ids'] === [])
        <span class="muted" data-no-document>No document in the vault</span>
    @else
        @foreach ($row['document_ids'] as $i => $id)
            <a href="{{ route('taxes.documents.show', $id) }}">{{ $row['documents'][$i] }}</a>@if (! $loop->last)<br>@endif
        @endforeach
    @endif
</td>

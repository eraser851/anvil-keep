{{--
    "Document in the vault" on a payment's or a gift's form (Keep 0.6, plan sections C and D,
    Z13): the statement or receipt it came with, if the person names one. Optional; Keep never
    says one is needed.
      documents  App\Models\TaxDocument, newest tax year first; value  the id chosen, or null
--}}
<div class="field">
    <label for="doc-pick">Document in the vault <span class="optional">(optional)</span></label>
    <select id="doc-pick" name="document" aria-describedby="doc-pick-help">
        <option value="">None</option>
        @foreach ($documents as $document)
            <option value="{{ $document->id }}" @selected((int) $value === $document->id)>{{ $document->title }} ({{ $document->tax_year }})</option>
        @endforeach
    </select>
    <p class="help" id="doc-pick-help">@if ($documents->isEmpty())No document in the vault yet. Add one on <a href="{{ route('taxes.documents') }}">Taxes › Documents</a>.@else The statement or receipt it came with, if you keep one in the vault.@endif</p>
</div>

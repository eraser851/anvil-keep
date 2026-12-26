@extends('anvil-ui::layouts.app')

{{--
    "Remove now" asks first (Keep 0.6, plan section B): the document, that this can't be
    undone, and the button. Payments and gifts that name it keep their figures.
      document, year
--}}

@use('App\Support\Show')

@section('title', 'Remove '.$document->title.' for good?')
@section('eyebrow', 'Taxes')
@section('heading', 'Remove '.$document->title.' for good?')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg narrow">
        <section class="panel stack" aria-labelledby="rm">
            <div class="panel-heading"><div><h2 id="rm">This can't be undone</h2></div></div>
            <dl class="facts">
                <dt>Document</dt><dd class="file-name">{{ $document->title }}</dd>
                <dt>Kind</dt><dd>{{ $document->kindLabel() }}</dd>
                <dt>Tax year</dt><dd>{{ $document->tax_year }}</dd>
                @if ($document->storedFile !== null)
                    <dt>File</dt><dd>{{ $document->typeLabel() }}, {{ $document->storedFile->size() }}</dd>
                @endif
            </dl>
            <p>The document and its encrypted file are deleted from the data folder now, not after 30 days, unless a transaction has the same file attached. This can't be undone. A payment or a gift that names it keeps its figures. A backup made before now still has it.</p>
            <p class="muted">The history keeps a record that it was removed, and its title.</p>
            <form class="form-actions" method="post" action="{{ route('taxes.documents.destroy', $document) }}" novalidate>
                @csrf
                @method('DELETE')
                <button type="submit" class="button danger">Remove it for good</button>
                <a class="button secondary" href="{{ route('taxes.documents', ['year' => $document->tax_year]) }}">Keep it</a>
            </form>
        </section>
    </div>
@endsection

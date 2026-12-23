@extends('anvil-ui::layouts.app')

{{--
    Taxes › Package (Keep 0.6, plan section F, Z14 to Z16, Z21; mockups package, package-empty,
    package-failed): one ZIP for a tax year, made when asked and not kept. The sections to put in
    (each with its CSV and its count of rows), the year's documents decrypted only if ticked, what
    the ZIP will hold, and, once a package was made, what changed since. A package that couldn't
    be made says why, and nothing was downloaded.
      year, years, anything, data (PackageData::year or null), documents (with a file), since
      (PackageMaker::changesSince or null), failedDocument, chosen,
      vaultLocked (Keep 0.7: the documents can't be put in before the vault is unlocked)
--}}

@use('App\Support\Show')
@use('App\Taxes\PackageData')
@use('App\Taxes\PackageMaker')

@section('title', 'Package for '.$year)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')
        @if ($errors->has('form'))
            <div class="notice danger" role="alert" data-package-failed>
                <p>{{ $errors->first('form') }}</p>
                @if ($failedDocument !== null)
                    <p><a href="{{ route('taxes.documents.show', $failedDocument) }}">See the document</a>, or make the package without the documents.</p>
                @endif
            </div>
        @else
            @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['sections' => 'pk-sections', 'year' => 'pk-year']])
        @endif

        @include('taxes.year-pick', ['route' => 'taxes.package', 'id' => 'pk-year'])

        @if ($since !== null && $since['changes'] !== [])
            <div class="notice warning" role="note" data-package-changed>
                <strong>Changed since the package of {{ Show::day($since['package']->made_at) }}.</strong>
                {{ Show::count(count($since['changes']), 'change') }} to what it listed. Keep doesn't stop a change; make the package again to bring your preparer the new figures.
                <a href="{{ route('taxes.package.changes', ['year' => $year]) }}">What changed</a>
            </div>
        @elseif ($since !== null)
            <p class="muted small" data-package-made>Last made {{ Show::moment($since['package']->made_at) }}. Nothing it lists has changed since.</p>
        @endif

        <section class="panel stack" aria-labelledby="pk-head">
            <div class="panel-heading"><div><p class="eyebrow">Tax year {{ $year }}</p><h2 id="pk-head">A package for your preparer</h2></div></div>

            @if (! $anything)
                <p id="pk-why">Nothing recorded for {{ $year }}: no tagged item, payment, document or sale.</p>
            @else
                <p class="notice info" role="note">{{ PackageMaker::DISCLAIMER }}</p>
                <p>One ZIP: a PDF summary, one CSV per section and a manifest with each file's SHA-256. Every figure in the PDF carries a reference, such as MED-3, that names its CSV and row. Made when you ask, and not kept by Keep.</p>
                <p class="muted small" data-sign-rule>Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total. In the CSVs, <code>amount</code> follows this rule and <code>recorded_amount</code> is the amount as Keep stores it, with a minus for money out.</p>
            @endif

            <form method="post" action="{{ route('taxes.package.make') }}" class="stack" novalidate>
                @csrf
                <input type="hidden" name="year" value="{{ $year }}">
                <fieldset class="stack-sm" id="pk-sections">
                    <legend>Sections</legend>
                    @foreach (PackageData::SECTIONS as $key => $section)
                        <label class="choice"><input type="checkbox" name="sections[]" value="{{ $key }}" @checked($anything && in_array($key, (array) $chosen, true)) @disabled(! $anything)><span>{{ $section['title'] }} <span class="muted small">{{ $section['file'] }}@if ($data !== null), {{ Show::count(count($data[$key]['rows']), 'row') }}@endif</span></span></label>
                    @endforeach
                </fieldset>
                @can('open-vault-files')
                <fieldset class="stack-sm">
                    <legend>Documents</legend>
                    <label class="choice"><input type="checkbox" name="documents" value="1" aria-describedby="pk-doc-help" @checked(old('documents') === '1') @disabled(! $anything || $documents === 0)><span>{{ $documents > 0 ? 'Include the '.Show::count($documents, 'document').' for the year, decrypted' : 'Include the documents for the year, decrypted' }}</span></label>
                    <p class="help" id="pk-doc-help">Off unless you tick it. The ZIP is not encrypted: anyone who gets it can read what is in it.</p>
                    @if ($vaultLocked && $anything && $documents > 0)
                        <p class="notice info" role="note" data-vault-is-locked>The vault is locked, so the documents can't be put in yet. <a href="{{ route('taxes.documents', ['year' => $year, 'after' => 'package']) }}">Unlock the vault</a></p>
                    @endif
                </fieldset>
                @endcan
                <div class="form-actions">
                    <button type="submit" class="button primary" @disabled(! $anything) @if (! $anything) aria-describedby="pk-why" @endif>Make the package</button>
                </div>
            </form>
        </section>

        @if ($data !== null)
            <section class="panel stack" aria-labelledby="pk-files">
                <div class="panel-heading"><div><p class="eyebrow">What it will hold</p><h2 id="pk-files">Files</h2></div></div>
                <ul class="stack-sm" data-package-files>
                    <li>summary.pdf, {{ Show::count(1 + count(PackageData::SECTIONS), 'page') }} with every section</li>
                    @foreach (PackageData::SECTIONS as $key => $section)
                        <li>{{ $section['file'] }}, {{ Show::count(count($data[$key]['rows']), 'row') }}</li>
                    @endforeach
                    <li>manifest.json</li>
                </ul>
                @if ($documents > 0 && Gate::allows('open-vault-files'))
                    <p class="muted small">With the documents ticked, documents/ holds the {{ Show::count($documents, 'file') }} too.</p>
                @endif
            </section>
        @endif
    </div>
@endsection

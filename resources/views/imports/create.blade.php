@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Import a statement')
@section('heading', 'Import a statement')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), 'Import a statement' => null]" />
@endsection

@section('content')
    @include('imports.steps', ['at' => 1])
    @include('partials.status')

    <div class="page-grid">
        <section class="panel" aria-label="The file and the account">
            @if ($accounts->isEmpty())
                <div class="stack">
                    <p>A statement goes into one of your accounts, so add an account first. An OFX or QFX file can also add its accounts itself: choose "Let the file say".</p>
                </div>
            @endif
            <form class="stack-lg" method="post" action="{{ route('imports.upload') }}" enctype="multipart/form-data" novalidate>
                @csrf
                {{-- Keep 0.3 (W10; mockup import-from-app): a bank's file, or another app's with its preset. --}}
                @php $from = old('source', request()->query('source', 'bank')); @endphp
                <fieldset class="preset-list">
                    <legend>Where the file comes from</legend>
                    <label class="preset"><input type="radio" name="source" value="bank" @checked($from === 'bank')> <strong>Your bank or card</strong><span class="muted">CSV, OFX or QFX, as your bank's website gives it.</span></label>
                    <label class="preset"><input type="radio" name="source" value="ynab" @checked($from === 'ynab')> <strong>YNAB</strong><span class="muted">The register export (a CSV): Account, Date, Payee, Category, Outflow, Inflow.</span></label>
                    <label class="preset"><input type="radio" name="source" value="mint-monarch" @checked($from === 'mint-monarch')> <strong>Mint or Monarch</strong><span class="muted">The transactions export (a CSV). Keep tells the two apart by their columns.</span></label>
                    <label class="preset"><input type="radio" name="source" value="qif" @checked($from === 'qif')> <strong>QIF</strong><span class="muted">From Quicken, and many banks still offer it.</span></label>
                </fieldset>
                <div class="field">
                    <label for="imp-file">Statement file</label>
                    <input id="imp-file" name="file" type="file" accept=".ofx,.qfx,.csv,.txt,.qif" aria-describedby="imp-file-help{{ $errors->has('file') ? ' imp-file-error' : '' }}" @error('file') aria-invalid="true" @enderror>
                    <p class="help" id="imp-file-help">OFX, QFX or CSV from your bank's or card's website, or another app's export. Keep reads it on this computer; nothing is sent anywhere.</p>
                    @error('file')
                        <p class="error" id="imp-file-error">{{ $message }}</p>
                    @enderror
                </div>
                <div class="field">
                    <label for="imp-account">Into which account</label>
                    <select id="imp-account" name="account" aria-describedby="imp-account-help{{ $errors->has('account') ? ' imp-account-error' : '' }}" @error('account') aria-invalid="true" @enderror>
                        <option value="auto" @selected((string) $selected === 'auto')>Let the file say (OFX, QFX)</option>
                        @include('partials.account-options', ['accounts' => $accounts, 'selected' => (string) $selected === 'auto' ? null : $selected])
                    </select>
                    <p class="help" id="imp-account-help">An OFX or QFX file names its account, and Keep matches it by the bank's ids. A CSV file doesn't, so choose the account. For another app's file, you can choose it on the next step.</p>
                    @error('account')
                        <p class="error" id="imp-account-error">{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-actions">
                    <button type="submit" class="button primary">Continue</button>
                    <a href="{{ route('imports.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        <div class="stack-lg">
            <section class="panel" aria-labelledby="which-title">
                <div class="panel-heading"><div><p class="eyebrow">Tip</p><h2 id="which-title">Which file to download</h2></div></div>
                <div class="stack-sm">
                    <p>Most banks offer several formats on their download page. Choose OFX or QFX (called Quicken, Money or Web Connect) when you can: it carries the bank's own id for each transaction, so a duplicate is found exactly.</p>
                    <p class="muted">Choose CSV (spreadsheet or Excel) when that's all there is. Keep asks which column is which the first time, and remembers.</p>
                    <p class="muted">Coming from another app? YNAB's, Mint's and Monarch's exports and QIF files are read with their columns set, and their categories are matched to Keep's before the review. These presets were tested with sample files written to each format's published description, not with files exported from those apps.</p>
                </div>
            </section>
            @if ($recent->isNotEmpty())
                <section class="panel" aria-labelledby="recent-title">
                    <div class="panel-heading"><div><p class="eyebrow">Recent</p><h2 id="recent-title">Last imports</h2></div></div>
                    <ul class="stack-sm">
                        @foreach ($recent as $import)
                            <li><a href="{{ route('imports.show', $import) }}">{{ $import->file_name }}</a> <span class="meta">{{ $history->accountNames($import) }} · {{ lcfirst(Show::relativeMoment($import->imported_at)) }}</span></li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
@endsection

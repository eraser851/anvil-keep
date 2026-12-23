@extends('anvil-ui::layouts.base')

{{--
    The recovery key's printed sheet (Keep 0.7, plan section C, H11; mockup recovery-print), on a page with
    nothing else on it. What the printer doesn't need (.no-print) is left off the paper.
      recovery   App\Vault\RecoveryKey
      household  its name, or null
      made       when, in the household's time zone
      inSetup    whether this is step 2 of turning it on, with a page to go back to
--}}

@section('title', 'Recovery key for the documents')

@section('body')
    <a class="skip-link" href="#main">Skip to the page</a>
    <nav class="sheet-bar no-print" aria-label="This sheet">
        <button type="button" class="button primary" data-print hidden>Print this page</button>
        @if ($inSetup)
            <a href="{{ route('passphrase.recovery-key') }}">Back to the recovery key</a>
        @else
            <span>Close this tab to go back to the recovery key.</span>
        @endif
    </nav>
    <main id="main" class="pdf-doc key-sheet stack" tabindex="-1">
        <h1>Recovery key for the documents</h1>
        <p>@if ($household !== null)<strong>{{ $household }}</strong>, @endif{{ config('anvil.name') }}. Made <time datetime="{{ $made->format('Y-m-d') }}">{{ $made->format('F j, Y') }}</time>.</p>
        <p>This key opens the household's documents and attachments if the passphrase is forgotten. Keep it somewhere safe and apart from the computer. Anyone who has it and a copy of the data folder can open the documents.</p>
        <div class="table-wrap" role="region" aria-labelledby="sheet-cap" tabindex="0">
            <table class="report-table">
                <caption id="sheet-cap">The recovery key, group by group</caption>
                <thead><tr><th scope="col">Group</th><th scope="col">Characters</th></tr></thead>
                <tbody>
                    @foreach ($recovery->groups() as $i => $group)
                        <tr><th scope="row">Group {{ $i + 1 }}</th><td class="sheet-key">{{ $group }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p>Typed in one line: <span class="sheet-key sheet-line">{{ $recovery->text() }}</span>. Letters and digits only; there is no letter I, L, O or U, so 1 and 0 are always digits.</p>
        <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
        <p class="muted small">Making a new recovery key in Settings stops this one working.</p>
    </main>
@endsection

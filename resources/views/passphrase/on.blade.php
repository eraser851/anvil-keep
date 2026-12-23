@extends('anvil-ui::layouts.app')

{{--
    Settings › Documents passphrase while it is on (Keep 0.7, plan section C, H12 to H15; mockup vault-on):
    whether this session has the vault unlocked, changing the passphrase, a new recovery key, the backups from
    before it, and turning it off.
      status    App\Vault\PassphraseStatus
      unlocked  whether this session has
      older     the backups made before it was turned on, newest first
--}}

@use('App\Support\Show')
@use('App\Vault\OldWraps')

@section('title', 'Documents passphrase')
@section('eyebrow', 'Settings')
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')

        @if ($status->inTheClear > 0)
            <p class="notice warning" role="note" data-in-the-clear>{{ Show::count($status->inTheClear, 'attachment') }} from before the vault {{ $status->inTheClear === 1 ? 'is' : 'are' }} not encrypted yet, so the passphrase doesn't protect {{ $status->inTheClear === 1 ? 'it' : 'them' }}. Keep carries on by itself; <a href="{{ route('taxes.documents') }}">Taxes › Documents</a> says how far it is.</p>
        @endif
        @if ($status->oldWraps === OldWraps::LEFT)
            <p class="notice warning" role="note" data-old-wraps>What the vault's key was sealed with before may still be in the database file, which was in use. The next unlock clears it out.</p>
        @elseif ($status->oldWraps === OldWraps::NOT_PROMISED)
            <p class="notice info" role="note" data-old-wraps>This install keeps its records in MySQL or MariaDB. Keep can't promise that what the vault's key was sealed with before is gone from that server's own files and logs.</p>
        @endif

        <section class="panel stack" aria-labelledby="v-on">
            <div class="panel-heading"><div><p class="eyebrow">On since {{ Show::shortDay(Anvil\Core\Clock::local($status->since)) }}</p><h2 id="v-on">The vault is {{ $unlocked ? 'unlocked' : 'locked' }} in this session</h2></div></div>
            <p>It locks by itself after 15 minutes without use, when you sign out, and when the app lock locks. Anyone can still add a document or an attachment while it is locked; opening one asks for the passphrase.</p>
            @if ($unlocked)
                @include('passphrase.lock-button')
            @else
                <p><a class="button secondary" href="{{ route('taxes.documents', ['after' => 'settings']) }}">Unlock the vault</a></p>
            @endif
        </section>

        @if ($older !== [])
            <section class="panel stack" aria-labelledby="v-older" data-older-backups>
                <div class="panel-heading"><div><p class="eyebrow">Backups</p><h2 id="v-older">Remove the backups from before</h2></div></div>
                <p>{{ Show::count(count($older), 'backup was', 'backups were') }} made before the passphrase was turned on. Whoever has one and its backup key can open the documents in it without the passphrase, for as long as it is kept.</p>
                <p><a class="button primary" href="{{ route('passphrase.older-backups') }}">Remove {{ count($older) === 1 ? 'it' : 'them' }}</a></p>
            </section>
        @endif

        <section class="panel stack" aria-labelledby="v-change">
            <div class="panel-heading"><div><p class="eyebrow">Passphrase</p><h2 id="v-change">Change the passphrase</h2></div></div>
            <p>Asks for the current passphrase or the recovery key. The documents themselves aren't encrypted again; only the key that opens them is.</p>
            <p><a class="button secondary" href="{{ route('passphrase.edit') }}">Change the passphrase</a></p>
        </section>
        <section class="panel stack" aria-labelledby="v-replace">
            <div class="panel-heading"><div><p class="eyebrow">Recovery key</p><h2 id="v-replace">Make a new recovery key</h2></div></div>
            <p>The old key stops working at once. Print or save the new one before you leave the page.@if ($status->recoveryMadeAt !== null) The one in use was made {{ Show::shortDay(Anvil\Core\Clock::local($status->recoveryMadeAt)) }}.@endif</p>
            <p><a class="button secondary" href="{{ route('passphrase.new-key') }}">Make a new recovery key</a></p>
        </section>
        <section class="panel stack" aria-labelledby="v-offnow">
            <div class="panel-heading"><div><p class="eyebrow">Turn off</p><h2 id="v-offnow">Turn the passphrase off</h2></div></div>
            <p>The vault's key goes back to being kept with this install's own key, in the data folder. Anyone who can read the whole data folder could then open the documents again.</p>
            <p><a class="button danger" href="{{ route('passphrase.off') }}">Turn off the passphrase</a></p>
        </section>
        <p class="muted small">The passphrase protects the files in the vault: documents and attachments. Your accounts, transactions, budgets and the documents' titles stay readable to anyone who can read this computer's data folder.</p>
    </div>
@endsection

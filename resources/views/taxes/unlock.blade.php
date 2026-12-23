{{--
    The box that unlocks the vault, at the top of Taxes › Documents while it is locked (Keep 0.7, plan section
    C, H12; mockups documents-locked and documents-unlock-wrong).
      year   the tax year to come back to
      after  App\Http\LockedPage: what to go on with, or null
      wait   seconds until another try is taken
--}}
<section class="panel stack" aria-labelledby="d-unlock" data-vault-is-locked>
    <div class="panel-heading"><div><p class="eyebrow">The vault is locked</p><h2 id="d-unlock">Unlock to open a document</h2><p class="muted small">You can still add documents and attachments while it is locked.</p></div></div>
    <form method="post" action="{{ route('taxes.documents.unlock') }}" class="stack" novalidate>
        @csrf
        <input type="hidden" name="year" value="{{ $year }}">
        @if ($after !== null)<input type="hidden" name="after" value="{{ $after }}">@endif
        <x-anvil-ui::field name="passphrase" label="Documents passphrase" type="password" :secret="true" autocomplete="current-password" :help="$errors->has('passphrase') ? null : 'Unlocks the vault for you until you sign out, lock it, or leave Keep for 15 minutes.'" />
        @include('passphrase.wait')
        <div class="form-actions"><button type="submit" class="button primary">Unlock</button><a href="{{ route('taxes.documents.recover', array_filter(['year' => $year, 'after' => $after])) }}">Forgotten the passphrase?</a></div>
    </form>
</section>

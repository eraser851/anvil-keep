@extends('anvil-ui::layouts.app')

{{--
    A new recovery key, shown once (Keep 0.7, plan section C, H11; mockup vault-recovery): the answer to the
    form that made it. The browser is told not to store it, and its sheet and file are asked for with the key
    from this page, which nothing else has. The sheet opens in a tab of its own: this page can't be come back to.
      recovery  App\Vault\RecoveryKey
--}}

@section('title', 'Your new recovery key')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Your new recovery key' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        <div class="notice success" role="status"><strong>The new recovery key is in use.</strong> The old one no longer works.</div>
        <section class="panel stack" aria-labelledby="v-rec">
            <div class="panel-heading"><div><p class="eyebrow">Shown once</p><h2 id="v-rec">Your new recovery key</h2></div></div>
            <p>If the passphrase is ever forgotten, this key opens the documents instead. It is shown only now. Keep stores it only in a form that can't be read back.</p>
            @include('passphrase.key-groups')
            <div class="cluster">
                <form method="post" action="{{ route('passphrase.recovery-key.print') }}" target="_blank">
                    @csrf
                    <input type="hidden" name="recovery_key" value="{{ $recovery->text() }}">
                    <button type="submit" class="button secondary">Print<span class="visually-hidden"> (opens in a new tab)</span></button>
                </form>
                <form method="post" action="{{ route('passphrase.recovery-key.file') }}">
                    @csrf
                    <input type="hidden" name="recovery_key" value="{{ $recovery->text() }}">
                    <button type="submit" class="button secondary">Download as a file</button>
                </form>
            </div>
            <p>Keep it apart from this computer: printed in a drawer, or in a password manager. Print or save it before you leave this page.</p>
            <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
            <div class="form-actions"><a class="button primary" href="{{ route('passphrase.show') }}">I have it: done</a></div>
        </section>
    </div>
@endsection

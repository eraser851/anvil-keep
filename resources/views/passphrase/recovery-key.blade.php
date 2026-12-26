@extends('anvil-ui::layouts.app')

{{--
    Turning the passphrase on, step 2 of 2 (Keep 0.7, plan section C, H11 and H15; mockups vault-recovery and
    vault-recovery-wrong): the recovery key, and two groups of it typed back. After a group typed wrong this
    page is the answer to the form itself, with what was typed in it: none of it goes in the session.
      recovery  App\Vault\RecoveryKey
      typed     group number => what was typed
      wrong     field => message
--}}

@section('title', 'Your recovery key')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Your recovery key' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        @include('passphrase.problems', ['labels' => ['recovery_key_group_3' => 'Group 3', 'recovery_key_group_7' => 'Group 7']])
        <section class="panel stack" aria-labelledby="v-rec">
            <div class="panel-heading"><div><p class="eyebrow">Step 2 of 2</p><h2 id="v-rec">Your recovery key</h2></div></div>
            <p>If the passphrase is ever forgotten, this key opens the documents instead. It is shown only now. Keep stores it only in a form that can't be read back.</p>
            @include('passphrase.key-groups')
            <div class="cluster">
                <a class="button secondary" href="{{ route('passphrase.recovery-key.sheet') }}">Print</a>
                <form method="post" action="{{ route('passphrase.recovery-key.file') }}">
                    @csrf
                    <button type="submit" class="button secondary">Download as a file</button>
                </form>
            </div>
            <p>Keep it apart from this computer: printed in a drawer, or in a password manager.</p>
            <form method="post" action="{{ route('passphrase.confirm') }}" class="stack" novalidate>
                @csrf
                <fieldset class="choice-list">
                    <legend>To check you have it, type groups 3 and 7</legend>
                    @foreach (App\Vault\PassphraseSetup::ASKED as $number)
                        @php($error = $wrong['recovery_key_group_'.$number] ?? null)
                        <div class="field">
                            <label for="field-recovery-key-group-{{ $number }}">Group {{ $number }}</label>
                            <input id="field-recovery-key-group-{{ $number }}" name="recovery_key_group_{{ $number }}" type="text" autocomplete="off" value="{{ $typed[$number] ?? '' }}" autocapitalize="characters" spellcheck="false" maxlength="4" size="6" @if ($error !== null) aria-describedby="field-recovery-key-group-{{ $number }}-error" aria-invalid="true" @endif>
                            @if ($error !== null)<p class="error" id="field-recovery-key-group-{{ $number }}-error">{{ $error }}</p>@endif
                        </div>
                    @endforeach
                </fieldset>
                <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
                <div class="form-actions"><button type="submit" class="button primary">Turn on the passphrase</button><a href="{{ route('passphrase.show') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection

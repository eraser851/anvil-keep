@extends('anvil-ui::layouts.app')

{{--
    Changing the passphrase (Keep 0.7, plan section C, H15; the mockups' gallery: one page with step 1's
    boxes), with the present one or, asked for by a link, the recovery key.
      withRecoveryKey  which of the two
      wait             seconds until another try is taken
--}}

@php($box = $withRecoveryKey ? 'recovery_key' : 'passphrase')

@section('title', 'Change the passphrase')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Change the passphrase' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        @include('passphrase.problems', ['labels' => [$box => $withRecoveryKey ? 'Recovery key' : 'The passphrase now', 'new_passphrase' => 'A new passphrase', 'new_passphrase_again' => 'The new passphrase again', 'understood' => 'Type “I understand”']])
        <section class="panel stack" aria-labelledby="v-edit">
            <div class="panel-heading"><div><h2 id="v-edit">Change the passphrase</h2></div></div>
            <p>The documents themselves aren't encrypted again; only the key that opens them is. The vault then locks for everyone who has it unlocked, you too, and the new passphrase unlocks it. The recovery key stays the same.</p>
            <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
            <form method="post" action="{{ route('passphrase.update') }}" class="stack" novalidate>
                @csrf
                @if ($withRecoveryKey)
                    <input type="hidden" name="with" value="recovery-key">
                    <x-anvil-ui::field name="recovery_key" label="Recovery key" :secret="true" autocomplete="off" autocapitalize="characters" spellcheck="false" help="The eight groups of four, with or without the dashes." />
                    <p><a href="{{ route('passphrase.edit') }}">Use the passphrase instead</a></p>
                @else
                    <x-anvil-ui::field name="passphrase" label="The passphrase now" type="password" :secret="true" autocomplete="current-password" />
                    <p><a href="{{ route('passphrase.edit', ['with' => 'recovery-key']) }}">Use the recovery key instead</a></p>
                @endif
                @include('passphrase.wait')
                <x-anvil-ui::field name="new_passphrase" label="A new passphrase" type="password" :secret="true" autocomplete="new-password" help="At least {{ App\Vault\Passphrase::MIN_CHARACTERS }} characters. A few unrelated words are easiest to remember. It can't be your sign-in password." />
                <x-anvil-ui::field name="new_passphrase_again" label="The new passphrase again" type="password" :secret="true" autocomplete="new-password" />
                @include('passphrase.understood')
                <div class="form-actions"><button type="submit" class="button primary">Change the passphrase</button><a href="{{ route('passphrase.show') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection

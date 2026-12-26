@extends('anvil-ui::layouts.app')

{{-- Turning the passphrase on, step 1 of 2 (Keep 0.7, plan section C, H15; mockups vault-setup and vault-setup-short). Nothing is on until step 2. --}}

@section('title', 'Choose a passphrase')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Choose a passphrase' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        @include('passphrase.problems', ['labels' => ['passphrase' => 'Passphrase', 'passphrase_again' => 'The same passphrase again', 'understood' => 'Type “I understand”']])
        <section class="panel stack" aria-labelledby="v-set">
            <div class="panel-heading"><div><p class="eyebrow">Step 1 of 2</p><h2 id="v-set">Choose a passphrase</h2></div></div>
            <p>The passphrase protects the files in the vault: documents and attachments. Your accounts, transactions, budgets and the documents' titles stay readable to anyone who can read this computer's data folder.</p>
            <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
            <form method="post" action="{{ route('passphrase.choose') }}" class="stack" novalidate>
                @csrf
                <x-anvil-ui::field name="passphrase" label="Passphrase" type="password" :secret="true" autocomplete="new-password" help="At least {{ App\Vault\Passphrase::MIN_CHARACTERS }} characters. A few unrelated words are easiest to remember. It can't be your sign-in password." />
                <x-anvil-ui::field name="passphrase_again" label="The same passphrase again" type="password" :secret="true" autocomplete="new-password" />
                @include('passphrase.understood')
                <div class="form-actions"><button type="submit" class="button primary">Next: the recovery key</button><a href="{{ route('passphrase.show') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection

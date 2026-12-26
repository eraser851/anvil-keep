@extends('anvil-ui::layouts.app')

{{--
    Turning the passphrase off (Keep 0.7, plan section C, H15; the mockups' gallery: one page that asks, with
    step 1's boxes).
      wait  seconds until another try is taken
--}}

@section('title', 'Turn the passphrase off')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Turn the passphrase off' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        @include('passphrase.problems', ['labels' => ['passphrase' => 'Passphrase', 'understood' => 'Type “I understand”']])
        <section class="panel stack" aria-labelledby="v-stop">
            <div class="panel-heading"><div><h2 id="v-stop">Turn the passphrase off?</h2></div></div>
            <p>The vault's key goes back to being kept with this install's own key, in the data folder. Backups made from then on carry it, inside their own encryption. The recovery key stops working.</p>
            <p class="key-loss">Anyone who can read the whole data folder could then open the documents again.</p>
            <form method="post" action="{{ route('passphrase.turn-off') }}" class="stack" novalidate>
                @csrf
                <x-anvil-ui::field name="passphrase" label="Passphrase" type="password" :secret="true" autocomplete="current-password" />
                @include('passphrase.wait')
                @include('passphrase.understood')
                <div class="form-actions"><button type="submit" class="button danger">Turn off the passphrase</button><a href="{{ route('passphrase.show') }}">Cancel</a></div>
            </form>
            <p class="muted small">Forgotten it? <a href="{{ route('passphrase.edit', ['with' => 'recovery-key']) }}">Set a new one with the recovery key</a> first.</p>
        </section>
    </div>
@endsection

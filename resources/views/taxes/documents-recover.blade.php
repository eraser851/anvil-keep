@extends('anvil-ui::layouts.app')

{{--
    "Forgotten the passphrase?" (Keep 0.7, plan section C; mockup documents-recover): the recovery key opens
    the vault, and a new passphrase takes the forgotten one's place.
      year, documents, after, wait  as taxes.unlock and taxes.locked-list
--}}

@section('title', 'Unlock with the recovery key')
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        @include('partials.status')
        @include('passphrase.problems', ['labels' => ['recovery_key' => 'Recovery key', 'new_passphrase' => 'A new passphrase', 'new_passphrase_again' => 'The new passphrase again']])
        <section class="panel stack" aria-labelledby="d-unlock" data-vault-is-locked>
            <div class="panel-heading"><div><p class="eyebrow">The vault is locked</p><h2 id="d-unlock">Unlock with the recovery key</h2><p class="muted small">Then choose a new passphrase, so the recovery key goes back in its drawer.</p></div></div>
            <form method="post" action="{{ route('taxes.documents.recover.store') }}" class="stack" novalidate>
                @csrf
                <input type="hidden" name="year" value="{{ $year }}">
                @if ($after !== null)<input type="hidden" name="after" value="{{ $after }}">@endif
                <x-anvil-ui::field name="recovery_key" label="Recovery key" :secret="true" autocomplete="off" autocapitalize="characters" spellcheck="false" help="The eight groups of four, with or without the dashes." />
                @include('passphrase.wait')
                <x-anvil-ui::field name="new_passphrase" label="A new passphrase" type="password" :secret="true" autocomplete="new-password" help="The forgotten one stops working. At least {{ App\Vault\Passphrase::MIN_CHARACTERS }} characters." />
                <x-anvil-ui::field name="new_passphrase_again" label="The new passphrase again" type="password" :secret="true" autocomplete="new-password" />
                <div class="form-actions"><button type="submit" class="button primary">Unlock and save the new passphrase</button><a href="{{ route('taxes.documents', array_filter(['year' => $year, 'after' => $after])) }}">Use the passphrase instead</a></div>
            </form>
        </section>
        @include('taxes.locked-list', ['marks' => []])
    </div>
@endsection

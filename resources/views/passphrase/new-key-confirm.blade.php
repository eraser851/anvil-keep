@extends('anvil-ui::layouts.app')

{{--
    Asking first, before a new recovery key replaces the one in use (Keep 0.7, plan section C, H11).
      once  lets this page make one key, and no more
      made  when the one in use was made
--}}

@section('title', 'Make a new recovery key')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'Documents passphrase' => route('passphrase.show'), 'Make a new recovery key' => null]" />
@endsection
@section('heading', 'Documents passphrase')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')
        <section class="panel stack" aria-labelledby="v-new">
            <div class="panel-heading"><div><h2 id="v-new">Make a new recovery key?</h2></div></div>
            <p>The old key{{ $made === null ? '' : ', made '.App\Support\Show::shortDay(Anvil\Core\Clock::local($made)).',' }} stops working at once: throw away its printed sheet and its file. The passphrase stays the same, and the vault stays unlocked.</p>
            <p>The new one is shown once, on the next page. Print or save it before you leave that page.</p>
            <p class="key-loss">{{ App\Vault\Passphrase::KEY_LOSS }}</p>
            <form method="post" action="{{ route('passphrase.new-key.make') }}">
                @csrf
                <input type="hidden" name="once" value="{{ $once }}">
                <div class="form-actions"><button type="submit" class="button primary">Make a new recovery key</button><a href="{{ route('passphrase.show') }}">Cancel</a></div>
            </form>
        </section>
    </div>
@endsection

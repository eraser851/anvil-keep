@extends('anvil-ui::layouts.plain')

@use('Anvil\Platform\Install\Wizard')
@use('App\Install\CurrencyStep')

@section('title', 'Currency')

@section('content')
    <form method="post" action="{{ route('install.currency.store') }}" class="stack-lg" novalidate>
        @csrf

        @include('anvil-platform::install.partials.heading', ['step' => 'currency', 'title' => 'Currency'])

        <p class="muted">Keep keeps every account in one currency. Which one are your accounts in?</p>

        @include('anvil-platform::install.partials.errors')

        <div class="field">
            <label for="field-currency">Currency</label>
            <select id="field-currency" name="currency" aria-describedby="field-currency-help{{ $errors->has('currency') ? ' field-currency-error' : '' }}" @error('currency') aria-invalid="true" @enderror>
                @foreach ($choices as $code => $name)
                    <option value="{{ $code }}" @selected($selected === $code)>{{ CurrencyStep::label($code) }}</option>
                @endforeach
            </select>
            <p class="help" id="field-currency-help">It can't be changed after setup, and Keep never converts between currencies.</p>
            @error('currency')
                <p class="error" id="field-currency-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="cluster">
            <a class="button secondary" href="{{ route(Wizard::route(Wizard::previous('currency'))) }}">Back</a>
            <button type="submit" class="button primary">Continue</button>
        </div>
    </form>
@endsection

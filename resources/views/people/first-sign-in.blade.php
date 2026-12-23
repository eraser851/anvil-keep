@extends('anvil-ui::layouts.split')

{{-- "Choose your password" (Keep 0.7, plan section B; mockup first-sign-in): the only page open to someone who signed in with a one-time code. --}}

@section('title', 'Choose your password')
@section('status', $household ?? '')

@section('content')
    <div class="stack">
        <div class="stack-sm">
            <h1>Choose your password, {{ $person->firstName() }}</h1>
            <p class="muted">You signed in with the one-time code {{ $owner->name }} gave you. Choose a password of your own; the code then stops working.</p>
        </div>

        <form method="post" action="{{ route('first-sign-in.store') }}" class="stack" novalidate>
            @csrf
            <x-anvil-ui::field name="password" label="New password" type="password" :secret="true" autocomplete="new-password" help="At least 12 characters." required />
            <x-anvil-ui::field name="password_confirmation" label="The same password again" type="password" :secret="true" autocomplete="new-password" required />
            <div class="form-actions"><button type="submit" class="button primary">Save and go on</button></div>
        </form>

        <form method="post" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="button secondary">Sign out instead</button>
        </form>
    </div>
@endsection

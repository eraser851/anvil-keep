@extends('anvil-ui::layouts.app')

{{--
    Settings › People › one person (Keep 0.7, plan section B; mockup person-edit): their role, a new
    code for a forgotten password, and turning them off or removing them, each button beside what it
    does. Someone turned off or removed has one thing to do instead: turn them on again.
      person        App\Models\HouseholdPerson
      owner         the account made at setup
      lastSignedIn  when, or null
      now           this moment
--}}

@use('Anvil\Core\Clock')
@use('App\Support\Show')

@php
    $name = $person->user->name;
    $first = $person->firstName();
    $added = Clock::local($person->created_at);
@endphp

@section('title', $name)
@section('eyebrow', 'Settings')
@section('heading', $name)

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')

        <section class="panel" aria-labelledby="edit">
            <div class="panel-heading"><div><p class="eyebrow"><a href="{{ route('people.index') }}">Settings › People</a></p><h2 id="edit">{{ $name }}</h2></div></div>
            <form method="post" action="{{ route('people.update', $person) }}" class="stack">
                @csrf
                @method('PUT')
                <p>Signs in as <strong>{{ $person->user->email }}</strong>. Added <time datetime="{{ $added->format('Y-m-d') }}">{{ $added->format('M j, Y') }}</time>, @if ($lastSignedIn !== null)last signed in <time datetime="{{ Clock::local($lastSignedIn)->format('Y-m-d') }}">{{ Clock::local($lastSignedIn)->format('M j, Y') }}</time>.@else not signed in yet.@endif <a href="{{ route('people.history', $person) }}">What {{ $first }} did</a></p>
                @if ($person->maySignIn() && $person->must_choose_password)
                    <p class="muted">{{ $person->codeRanOut($now) ? "The one-time code {$first} was given ran out before a password was chosen. Make a new one below." : "{$first} has a one-time code, which works until ".Show::endedAt($person->code_expires_at).', and has not chosen a password yet.' }}</p>
                @endif
                @include('people.role-choice', ['chosen' => old('role', $person->role->value), 'full' => false])
                <div class="form-actions"><button type="submit" class="button primary">Save the role</button></div>
            </form>
        </section>

        @if ($person->maySignIn())
            <section class="panel" aria-labelledby="code">
                <div class="panel-heading"><div><p class="eyebrow">Forgotten password</p><h2 id="code">Make a new one-time code</h2></div></div>
                <div class="stack">
                    <p>Replaces {{ $first }}'s password with a new one-time code, signs {{ $first }} out everywhere, and shows you the code once.</p>
                    <form method="post" action="{{ route('people.code', $person) }}">
                        @csrf
                        <button type="submit" class="button secondary">Make a new code</button>
                    </form>
                </div>
            </section>
            <section class="panel" aria-labelledby="off">
                <div class="panel-heading"><div><p class="eyebrow">Turn off or remove</p><h2 id="off">Stop {{ $first }} signing in</h2></div></div>
                <div class="stack">
                    <p>Turning off signs {{ $first }} out at once and stops them signing in, until you turn them on again with a new code. Removing does the same and moves them to “Removed”. Either way their name stays in the history beside everything they did.</p>
                    <div class="cluster">
                        <form method="post" action="{{ route('people.turn-off', $person) }}">
                            @csrf
                            <button type="submit" class="button secondary">Turn off</button>
                        </form>
                        <form method="post" action="{{ route('people.destroy', $person) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="button danger">Remove {{ $first }}</button>
                        </form>
                    </div>
                </div>
            </section>
        @else
            <section class="panel" aria-labelledby="on">
                <div class="panel-heading"><div><p class="eyebrow">{{ $person->removed_at !== null ? 'Removed' : 'Turned off' }}</p><h2 id="on">Turn {{ $first }} on again</h2></div></div>
                <div class="stack">
                    <p>{{ $first }} can't sign in. Turning them on again makes a new one-time code, which is shown to you once; their old password no longer works.@if ($person->removed_at !== null) They come back to the list of people too.@endif</p>
                    <div class="cluster">
                        <form method="post" action="{{ route('people.turn-on', $person) }}">
                            @csrf
                            <button type="submit" class="button secondary">Turn on with a new code</button>
                        </form>
                        @if ($person->removed_at === null)
                            <form method="post" action="{{ route('people.destroy', $person) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="button danger">Remove {{ $first }}</button>
                            </form>
                        @endif
                    </div>
                    @if ($person->removed_at === null)
                        <p class="muted small">Removing moves them to “Removed”. Their name stays in the history beside everything they did.</p>
                    @endif
                </div>
            </section>
        @endif

        <p class="muted small">The owner can't be changed or removed here. The owner is {{ $owner->name }}, the account made at setup.</p>
    </div>
@endsection

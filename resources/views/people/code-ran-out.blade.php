@extends('anvil-ui::layouts.split')

{{--
    "This code has run out" (Keep 0.7, plan section B; mockup first-sign-in-expired). When it ended
    and whom to ask are said only to the person the code belonged to, right after it signed them out
    (ended and owner are null for anyone else who opens this address).
--}}

@section('title', 'This code has run out')
@section('status', $ended === null ? '' : ($household ?? ''))

@section('content')
    <div class="stack">
        <h1>This code has run out</h1>
        <div class="notice warning" role="alert"><strong>You were not signed in.</strong> One-time codes work for {{ App\People\People::CODE_HOURS }} hours{{ $ended === null ? '' : ', and this one ended on '.$ended }}.</div>
        <p class="muted">Ask {{ $owner === null ? 'the person' : $owner->name.',' }} who looks after this household's Keep{{ $owner === null ? '' : ',' }} for a new code.</p>
        <p><a class="button secondary" href="{{ route('login') }}">Back to signing in</a></p>
    </div>
@endsection

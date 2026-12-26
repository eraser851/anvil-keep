@extends('anvil-ui::layouts.app')

{{--
    A one-time code, shown once (Keep 0.7, plan section B; mockup person-code): the answer to the
    form that made it, never an address of its own. The browser is told not to store it.
      person   App\Models\HouseholdPerson
      code     App\People\OneTimeCode
      heading  the page's heading
      done     what was done, and detail, for the notice
--}}

@use('Anvil\Core\Clock')

@section('title', 'One-time code')
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'People' => route('people.index'), 'One-time code' => null]" />
@endsection
@section('heading', $heading)

@section('content')
    @php
        $first = $person->firstName();
        $until = Clock::local($code->expiresAt);
    @endphp
    <div class="stack-lg form-narrow">
        <div class="notice success" role="status"><strong>{{ $done }}</strong> {{ $detail }}</div>
        <section class="panel" aria-labelledby="code">
            <div class="panel-heading"><div><p class="eyebrow">Shown once</p><h2 id="code">{{ $first }}'s one-time code</h2></div></div>
            <div class="stack">
                <p>{{ $first }} signs in with the sign-in name <strong>{{ $person->user->email }}</strong> and this code as the password. Keep then asks them to choose their own password, and the code stops working.</p>
                {{-- Each character by itself, so a screen reader spells the group instead of saying it as a word. --}}
                <ol class="key-groups" aria-label="The one-time code, in three groups of four">
                    @foreach ($code->groups() as $i => $group)
                        <li><span class="group-number">Group {{ $i + 1 }}</span>{!! implode('<span class="visually-hidden"> </span>', array_map(e(...), str_split($group))) !!}</li>
                    @endforeach
                </ol>
                <p>The code works until <time datetime="{{ $until->format('Y-m-d\TH:i') }}">{{ $until->format('F j, Y') }}</time> at {{ $until->format('g:i A') }} ({{ App\People\People::CODE_HOURS }} hours). Keep doesn't show it again: if it is lost or runs out, make a new one from {{ $first }}'s row.</p>
                <div class="form-actions"><a class="button primary" href="{{ route('people.index') }}">Done</a></div>
            </div>
        </section>
    </div>
@endsection

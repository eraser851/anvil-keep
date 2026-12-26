@extends('anvil-ui::layouts.app')

{{--
    "What they did" (Keep 0.7, plan section B, H8; mockup person-activity): one person's history by
    day, newest first (App\History\WhatTheyDid), for the owner.
      person   App\Models\HouseholdPerson
      days     day => its lines
      earlier  the day the next page starts before, or null
      before   the day this page starts before, or null for the newest
--}}

@use('App\Support\Show')

@php
    $name = $person->user->name;
@endphp

@section('title', "What {$name} did")
@section('eyebrow')
    <x-crumbs :trail="['Settings' => route('settings'), 'People' => route('people.index'), $name => route('people.edit', $person), 'What they did' => null]" />
@endsection
@section('heading', "What {$name} did")

@section('content')
    <div class="stack-lg">
        <p class="lead">What {{ $name }} did, newest first. Changes Keep makes by itself name what started them (“by the rule Groceries, during {{ $person->firstName() }}'s import”).</p>
        @forelse ($days as $day => $lines)
            <section class="panel" aria-labelledby="day-{{ $day }}">
                <div class="panel-heading"><div><h2 id="day-{{ $day }}">{{ Show::day($day) }}</h2></div></div>
                <ul class="day-list">
                    @foreach ($lines as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
            </section>
        @empty
            <section class="panel"><p>Nothing{{ $before === null ? ' yet' : ' before '.Show::day($before) }}.</p></section>
        @endforelse
        <div class="cluster">
            @if ($earlier !== null)
                <a class="button secondary" href="{{ route('people.history', ['person' => $person, 'before' => $earlier]) }}">Earlier than {{ Show::day($earlier) }}</a>
            @endif
            @if ($before !== null)
                <a class="button secondary" href="{{ route('people.history', $person) }}">The newest</a>
            @endif
            <a class="button secondary" href="{{ route('people.index') }}">Back to People</a>
        </div>
    </div>
@endsection

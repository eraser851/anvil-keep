@extends('anvil-ui::layouts.app')

@section('title', 'Plan')
@section('eyebrow', 'Plan')
@section('heading', 'Plan')

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <x-planned>Net worth over time, goals, cash-flow planning, a get-out-of-debt planner and investments.</x-planned>
    </div>
@endsection

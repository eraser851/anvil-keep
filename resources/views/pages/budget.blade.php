@extends('anvil-ui::layouts.app')

@section('title', 'Budget')
@section('eyebrow', 'Budget')
@section('heading', 'Budget')

@section('content')
    <div class="stack-lg">
        <x-planned>Monthly budgets by category, with recurring bills, subscriptions and a bill calendar.</x-planned>
    </div>
@endsection

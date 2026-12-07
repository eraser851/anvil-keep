@extends('anvil-ui::layouts.app')

{{-- Plan › Debt with no loan or card owing money (Keep 0.4; mockup XM23). --}}

@section('title', 'Debt')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('plan.tabs')

    <div class="stack-lg">
        @include('partials.status')

        <x-empty-state illustration="accounts" title="No loans or cards with a balance">
            The planner works out a schedule for loan and credit-card accounts that are owed money. When one has a balance, it shows here.
            <x-slot:actions>
                <a class="button secondary" href="{{ route('accounts.index') }}">Your accounts</a>
            </x-slot:actions>
        </x-empty-state>

        @include('plan.debt-earlier')
    </div>
@endsection

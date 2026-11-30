@extends('anvil-ui::layouts.app')

{{-- Plan › Debt: the planner's screens come in a later step of Keep 0.4 (the plan's step 9). --}}

@section('title', 'Debt')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@section('content')
    @include('plan.tabs')

    <div class="stack-lg form-narrow">
        <section class="panel stack">
            <h2>The debt planner isn't built yet</h2>
            <p>Comparing payoff orders, a schedule to the cent and tracking against your payments come in a later step of this version.</p>
            <p><a href="{{ route('plan') }}">Back to Goals</a></p>
        </section>
    </div>
@endsection

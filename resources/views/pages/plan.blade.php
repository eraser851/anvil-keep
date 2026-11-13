@extends('anvil-ui::layouts.app')

{{-- Plan is out of the navigation until it is built (Keep 0.3, W12); an old bookmark lands here. --}}

@section('title', 'Plan')
@section('heading', "Plan isn't built yet")

@section('content')
    <div class="stack-lg form-narrow">
        <section class="panel stack">
            <p>Goals, an emergency-fund gauge, 30 days of cash flow and a debt planner are planned for a later version. Nothing here is built yet.</p>
            <p>Net worth over time is in Spending, under <a href="{{ route('reports.net-worth') }}">Reports</a>.</p>
            <p><a href="{{ route('home') }}">Back to Home</a></p>
        </section>
    </div>
@endsection

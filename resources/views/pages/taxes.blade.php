@extends('anvil-ui::layouts.app')

{{-- Taxes is out of the navigation until it is built (Keep 0.3, W12 and W13); an old bookmark lands here. --}}

@section('title', 'Taxes')
@section('heading', "Taxes isn't built yet")

@section('content')
    <div class="stack-lg form-narrow">
        <section class="panel stack">
            <p>Planned for a later version: deduction tracking and a year-end summary for your tax preparer. Nothing here is built yet.</p>
            <p class="notice">{{ config('anvil.name') }} organizes information. It is not tax advice and does not e-file.</p>
            <p><a href="{{ route('home') }}">Back to Home</a></p>
        </section>
    </div>
@endsection

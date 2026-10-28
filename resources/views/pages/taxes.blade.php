@extends('anvil-ui::layouts.app')

@section('title', 'Taxes')
@section('eyebrow', 'Taxes')
@section('heading', 'Taxes')

@section('content')
    <div class="stack-lg">
        @include('partials.status')

        <x-planned>Deductions, documents and estimated tax, organized all year.</x-planned>
        <p class="notice">{{ config('anvil.name') }} will organize information and print forms. It is not tax advice and does not e-file.</p>
    </div>
@endsection

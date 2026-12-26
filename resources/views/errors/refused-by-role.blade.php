@extends('anvil-ui::layouts.app')

{{--
    "Viewers can look but not change" (Keep 0.7, plan section B; mockup viewer-refused): see
    App\Http\RefusalPage, which gives the words. 403.
      area     the part of Keep, above the heading
      tab      the current tab under Spending, or null for the other parts
      title    the page's title and heading
      heading, why, ask, back, route
--}}

@section('title', $title)
@section('eyebrow', $area)
@section('heading', $title)
@section('own-way-back', 'yes')

@section('content')
    @if ($tab !== null)
        @include('partials.spending-tabs', ['tab' => $tab])
    @endif

    <div class="stack-lg form-narrow">
        <x-empty-state illustration="no-results" :title="$heading">
            {{ $why }}@if ($ask !== null) {{ $ask }}@endif
            <x-slot:actions><a class="button secondary" href="{{ route($route) }}">Back to {{ $back }}</a></x-slot:actions>
        </x-empty-state>
    </div>
@endsection

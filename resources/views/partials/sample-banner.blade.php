{{--
    "Sample data" on every page while the sample household is there (Keep 0.2, plan
    decision V11). Shown once a page, at the top: the tabs' partials and the status
    partial both include it, and whichever comes first shows it.
--}}
@php
    $showSample = ! request()->attributes->get('keep.sample-banner-shown', false) && app(App\Sample\SampleHousehold::class)->shows();
    request()->attributes->set('keep.sample-banner-shown', true);
@endphp
@if ($showSample)
    <div class="notice info sample-banner" role="status">
        <p><strong>Sample data.</strong> You are looking around the Moreno household, made up to show what Keep does. Nothing here is yours.</p>
        @can('manage-household')
            <a class="button secondary" href="{{ route('sample.remove') }}">Remove sample data</a>
        @endcan
    </div>
@endif

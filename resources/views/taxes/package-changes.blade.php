@extends('anvil-ui::layouts.app')

{{--
    Taxes › Package › What changed (Keep 0.6, plan section F, "Made, then changed"): every row
    added, changed or no longer counted in the sections of the year's last package since it was
    made. Keep doesn't stop a change; this only lists them.
      year, years, since (PackageMaker::changesSince)
--}}

@use('App\Support\Show')

@section('title', 'Changed since the package of '.Show::day($since['package']->made_at))
@section('eyebrow', 'Taxes')
@section('heading', 'Changed since the package of '.Show::day($since['package']->made_at))

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg">
        <section class="panel stack" aria-label="What changed">
            <p class="muted small">The package for {{ $year }}, made {{ Show::moment($since['package']->made_at) }}. Its rows are compared with what Keep lists now.</p>
            @if ($since['changes'] === [])
                <p>Nothing it lists has changed since.</p>
            @else
                <ul class="stack-sm" data-package-changes>
                    @foreach ($since['changes'] as $change)
                        <li>{{ $change }}</li>
                    @endforeach
                </ul>
            @endif
            <p><a class="button secondary" href="{{ route('taxes.package', ['year' => $year]) }}">Back to the package</a></p>
        </section>
    </div>
@endsection

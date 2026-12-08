@extends('anvil-ui::layouts.app')

{{--
    Removing the sample data (Keep 0.2, plan decision V11; mockup sample-remove): what goes,
    counted from the sample itself, and what stays.
--}}

@use('App\Support\Show')

@section('title', 'Remove sample data')
@section('heading', 'Remove sample data')

@section('eyebrow')
    <x-crumbs :trail="['Home' => route('home'), 'Sample data' => null]" />
@endsection

@section('content')
    <div class="narrow stack-lg">
        @include('partials.status')

        <section class="panel stack" aria-labelledby="rm-title">
            <div class="panel-heading"><div><p class="eyebrow">Sample data</p><h2 id="rm-title">Remove the sample household?</h2></div></div>
            <p>This removes exactly what the sample added, and nothing else:</p>
            <ul>
                <li>{{ Show::count($summary['accounts'], 'account') }} ({{ $summary['open'] }} open, {{ $summary['archived'] }} archived) and their {{ Show::count($summary['transactions'], 'transaction') }};</li>
                <li>{{ Show::count($summary['imports'], 'import') }}, with their rows;</li>
                @if (($summary['attachments'] ?? 0) > 0)
                    <li>{{ Show::count($summary['attachments'], 'file') }} you attached to its transactions, deleted from the data folder;</li>
                @endif
                @if ($summary['categories'] !== [])
                    <li>the {{ count($summary['categories']) === 1 ? 'category' : 'categories' }} it added ({{ Show::list($summary['categories']) }});</li>
                @endif
                <li>the budgets of {{ $summary['budget_months'] }} months, {{ Show::count($summary['moves'], 'move') }} between categories, {{ Show::count($summary['rules'], 'rule') }} and {{ $summary['recurring'] }} bills, subscriptions and paychecks;</li>
                <li>their history.</li>
            </ul>
            <p>Your settings, your sign-in, the household's name and the starter categories stay. Then Home offers to add your first account.</p>
            <div class="form-actions">
                <form method="post" action="{{ route('sample.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Remove sample data</button>
                </form>
                <a class="button secondary" href="{{ route('home') }}">Keep looking around</a>
            </div>
        </section>
    </div>
@endsection

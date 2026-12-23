{{--
    The tabs under Spending (mockup question KM3; Keep 0.2 adds Rules and Subscriptions,
    Keep 0.3 Reports, WM8):
    so the sidebar stays the five destinations plus Settings.
      tab    the current tab's route, where the page isn't the tab's own (Keep 0.7: a page refused to a viewer)
      whose  App\People\Whose: the choice goes along to the tabs that have one (Keep 0.7)
--}}
@include('partials.sample-banner')
@php
    $chosen = isset($whose) && ! $whose->isEveryone() ? ['whose' => $whose->key] : [];
    $tabs = [
        ['Transactions', 'spending', 'spending', $chosen],
        ['Accounts', 'accounts.index', 'accounts.index', $chosen],
        ['Imports', 'imports.index', 'imports.index', []],
        ['Categories', 'categories.index', 'categories.index', []],
        ['Rules', 'rules.index', 'rules.index', []],
        ['Subscriptions', 'subscriptions', 'subscriptions', []],
        ['Reports', 'reports.spending', 'reports.*', $chosen],
    ];
@endphp
<nav class="subnav" aria-label="Spending">
    <ul class="tabs">
        @foreach ($tabs as [$label, $to, $current, $query])
            <li><a href="{{ route($to, $query) }}" @if (isset($tab) ? $tab === $to : request()->routeIs($current)) aria-current="page" @endif>{{ $label }}</a></li>
        @endforeach
    </ul>
</nav>

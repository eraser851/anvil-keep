{{--
    The Settings pages as a list of links above each of them (Keep 0.7, mockup people), with
    only the ones this person may open. The shared layout includes the view that
    config('anvil.views.settings_navigation') names on every page; it shows on a Settings
    page, the shared platform's included, and nowhere else.
--}}
@inject('navigation', 'App\Support\Navigation')
@if (request()->routeIs(...$navigation->settings()['current']))
    <nav class="on-this-page settings-nav" aria-label="Settings">
        <ul>
            @foreach ($navigation->settingsPages() as $item)
                <li><a href="{{ route($item['route']) }}" @if (request()->routeIs($item['current'])) aria-current="page" @endif>{{ $item['label'] }}</a></li>
            @endforeach
        </ul>
    </nav>
@endif

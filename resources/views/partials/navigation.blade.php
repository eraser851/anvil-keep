{{--
    The sidebar navigation of Anvil Keep (the shared layout includes the view that
    config('anvil.views.navigation') names): the five destinations, then Settings
    apart (App\Support\Navigation). Its lines keep the layout's indentation.
--}}
@inject('navigation', 'App\Support\Navigation')
            <nav class="main-nav" aria-label="Main">
                <ul>
                    @foreach ($navigation->destinations() as $item)
                        <li><a href="{{ route($item['route']) }}" @if (request()->routeIs(...$item['current'])) aria-current="page" @endif>{{ $item['label'] }}</a></li>
                    @endforeach
                </ul>
                <ul class="nav-secondary">
                    <li><a href="{{ route($navigation->settings()['route']) }}" @if (request()->routeIs(...$navigation->settings()['current'])) aria-current="page" @endif>{{ $navigation->settings()['label'] }}</a></li>
                </ul>
                @if (app(App\Sample\SampleHousehold::class)->shows())
                    <p class="sample-mark"><span class="badge">Sample data</span> <a href="{{ route('sample.remove') }}">Remove it</a></p>
                @endif
            </nav>

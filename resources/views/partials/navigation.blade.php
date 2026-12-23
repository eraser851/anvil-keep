{{--
    The sidebar navigation of Anvil Keep (the shared layout includes the view that
    config('anvil.views.navigation') names, in the rail and again in the phone's
    menu): the destinations, then Settings apart (App\Support\Navigation), each an icon
    from the shared set and its words. Its lines keep the layout's indentation.
--}}
@use('Anvil\Ui\Icon')
@inject('navigation', 'App\Support\Navigation')
            <nav class="main-nav" aria-label="Main">
                <ul>
                    @foreach ($navigation->destinations() as $item)
                        <li><a href="{{ route($item['route']) }}" @if (request()->routeIs(...$item['current'])) aria-current="page" @endif><span class="nav-glyph">{{ Icon::svg($item['icon']) }}</span><span>{{ $item['label'] }}</span></a></li>
                    @endforeach
                </ul>
                <ul class="nav-secondary">
                    <li><a href="{{ route($navigation->settings()['route']) }}" @if (request()->routeIs(...$navigation->settings()['current'])) aria-current="page" @endif><span class="nav-glyph">{{ Icon::svg($navigation->settings()['icon']) }}</span><span>{{ $navigation->settings()['label'] }}</span></a></li>
                </ul>
                @if (app(App\Sample\SampleHousehold::class)->shows())
                    <p class="sample-mark"><span class="status">Sample data</span>@can('manage-household') <a href="{{ route('sample.remove') }}">Remove it</a>@endcan</p>
                @endif
            </nav>

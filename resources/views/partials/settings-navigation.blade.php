{{--
    The way back to Settings, above each of its pages. The shared layout includes the view that
    config('anvil.views.settings_navigation') names on every page; it shows on a Settings page,
    the shared platform's included, and nowhere else. A page that has its own way back shows
    that alone: one further in has the trail (<x-crumbs>) in the small label above its heading,
    and a refused page has a button (the section "own-way-back").
--}}
@inject('navigation', 'App\Support\Navigation')
@if (! request()->routeIs('settings') && request()->routeIs(...$navigation->settings()['current']) && ! $__env->hasSection('own-way-back') && ! str_contains($__env->yieldContent('eyebrow'), '<a '))
    <p class="settings-back no-print"><a href="{{ route('settings') }}">Back to Settings</a></p>
@endif

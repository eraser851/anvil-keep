@props(['title'])
@inject('navigation', 'App\Support\Navigation')
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-palette="{{ config('anvil.palette') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} - {{ config('anvil.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <a class="skip-link" href="#main">Skip to main content</a>
    <div class="shell">
        <div class="sidebar">
            <p class="brand">
                @if (config('anvil.logo'))
                    <img src="{{ asset(config('anvil.logo')) }}" alt="">
                @endif
                <span>{{ config('anvil.name') }}</span>
            </p>
            <nav class="nav" aria-label="Main">
                <ul>
                    @foreach ($navigation->destinations() as $item)
                        <li><x-nav-link :item="$item" /></li>
                    @endforeach
                </ul>
                <ul class="nav-secondary">
                    <li><x-nav-link :item="$navigation->settings()" /></li>
                </ul>
            </nav>
        </div>
        <main id="main" tabindex="-1">
            {{ $slot }}
        </main>
    </div>
</body>
</html>

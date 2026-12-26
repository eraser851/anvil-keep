@extends('anvil-ui::layouts.app')

{{--
    Settings: one plain list of its pages (the UI audit of December 25, 2026, sketch A). A page
    this person may not open is not in it.
      pages   App\Support\Navigation::settingsPages(): label, href, about
      states  by label, for a page with a state worth seeing: its words, and "tone" (danger or
              warning) for one that needs attention, or null
--}}

@section('title', 'Settings')
@section('heading', 'Settings')

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')

        <nav class="panel" aria-label="Settings">
            <ul class="settings-list">
                @foreach ($pages as $page)
                    <li>
                        <a href="{{ $page['href'] }}">{{ $page['label'] }}</a>
                        <p>@isset($states[$page['label']])<span class="{{ $states[$page['label']]['tone'] === null ? 'state' : 'status '.$states[$page['label']]['tone'] }}">{{ $states[$page['label']]['words'] }}</span> @endisset{{ $page['about'] }}</p>
                    </li>
                @endforeach
            </ul>
        </nav>
    </div>
@endsection

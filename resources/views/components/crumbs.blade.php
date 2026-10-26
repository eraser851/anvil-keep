{{--
    Where a page sits ("Spending / Accounts / Edit"), as links in the small label
    above the heading. The shared layout's label is a paragraph, so the trail is
    links in a line rather than a list.
      trail  [label => address, ...]; the last label, with no address, is this page
--}}
@props(['trail'])
<span class="visually-hidden">You are in: </span>@foreach ($trail as $label => $href)@if (! $loop->first)<span class="crumb-sep" aria-hidden="true"> / </span>@endif @if ($href !== null)<a href="{{ $href }}">{{ $label }}</a>@else<span aria-current="page">{{ $label }}</span>@endif @endforeach

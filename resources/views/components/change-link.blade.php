{{--
    A link to a page that changes something (Keep 0.7, plan section B): for those who may change the
    household, and nothing for a viewer, who would be refused there.
      text  true where the words are worth reading without the link, such as a bill's name
      hint  words for a screen reader after them, in the link only (": change this gift")
--}}@props(['text' => false, 'hint' => null])@if (Illuminate\Support\Facades\Gate::allows('change-household'))<a {{ $attributes }}>{{ $slot }}@if ($hint !== null)<span class="visually-hidden">{{ $hint }}</span>@endif</a>@elseif ($text)<span>{{ $slot }}</span>@endif
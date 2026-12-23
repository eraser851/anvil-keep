{{--
    An empty state with its engraved illustration (Keep 0.2, mockup question VM18): the
    drawing, a heading, one line of help and the actions.
      illustration  one of App\Support\Illustration::NAMES
      title         the heading
      plain         true inside a panel that is already there (no panel of its own)
      slot          the help, a sentence or two
      actions       the buttons and links (optional)
      viewer        the help for someone who may not change the household, where the slot says how to (Keep 0.7)
--}}
@props(['illustration', 'title', 'plain' => false, 'viewer' => null])
<section {{ $attributes->merge(['class' => $plain ? 'empty-state' : 'panel empty-state']) }}>
    {{ App\Support\Illustration::svg($illustration) }}
    <strong>{{ $title }}</strong>
    <p>@if ($viewer !== null && Illuminate\Support\Facades\Gate::denies('change-household')){{ $viewer }}@else{{ $slot }}@endif</p>
    @if (isset($actions) && trim($actions->toHtml()) !== '')
        <div class="cluster">{{ $actions }}</div>
    @endif
</section>

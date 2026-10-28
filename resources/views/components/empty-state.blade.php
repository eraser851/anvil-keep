{{--
    An empty state with its engraved illustration (Keep 0.2, mockup question VM18): the
    drawing, a heading, one line of help and the actions.
      illustration  one of App\Support\Illustration::NAMES
      title         the heading
      plain         true inside a panel that is already there (no panel of its own)
      slot          the help, a sentence or two
      actions       the buttons and links (optional)
--}}
@props(['illustration', 'title', 'plain' => false])
<section {{ $attributes->merge(['class' => $plain ? 'empty-state' : 'panel empty-state']) }}>
    {{ App\Support\Illustration::svg($illustration) }}
    <strong>{{ $title }}</strong>
    <p>{{ $slot }}</p>
    @isset($actions)
        <div class="cluster">{{ $actions }}</div>
    @endisset
</section>

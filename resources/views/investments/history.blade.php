{{--
    The change history of an investment activity or a security (Keep 0.5, step 8), as a
    transaction's edit page shows its own.
      history  Describe::entries(), newest first
      what     "this activity", "this security"
--}}
@if ($history !== [])
    <section class="panel" aria-labelledby="history-title">
        <div class="panel-heading"><div><p class="eyebrow">History</p><h2 id="history-title">Changes to {{ $what }}</h2><p class="muted small">Newest first. Every change is kept.</p></div></div>
        <ol class="history">
            @foreach ($history as $item)
                <li>
                    <p class="when"><time datetime="{{ $item['when']->toIso8601String() }}">{{ App\Support\Show::moment($item['when']) }}</time>@if ($item['who'] !== null) · {{ $item['who'] }}@endif</p>
                    <p>{{ $item['text'] }}</p>
                </li>
            @endforeach
        </ol>
    </section>
@endif

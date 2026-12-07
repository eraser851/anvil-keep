{{-- The plans kept before, archived and read-only (Keep 0.4, X13: "Start again from today"). --}}
@use('App\Support\Show')
@if ($earlier->isNotEmpty())
    <section class="panel" aria-labelledby="dp-earlier">
        <div class="panel-heading"><div><p class="eyebrow">Kept, read-only</p><h2 id="dp-earlier">Plans before this one</h2></div></div>
        <ul class="term-list">
            @foreach ($earlier as $old)
                <li><a href="{{ route('plan.debt.show', $old) }}">{{ $old->name }}</a> <span class="muted">· {{ $old->budget()->format() }} a month · set aside {{ Show::shortDay($old->updated_at?->setTimezone(config('app.timezone'))) }}</span></li>
            @endforeach
        </ul>
    </section>
@endif

{{--
    The emergency-fund gauge (Keep 0.4, X4 and X17): the months covered as text, then a
    horizontal bar with a labelled tick at the target (decorative: the sentence says the
    same, "below your target" in words), and the arithmetic behind it. The states with no
    number say why.
      gauge  App\Plan\Gauge\GaugeFigures
--}}
@use('App\Plan\Gauge\GaugeBar')
@use('App\Plan\Gauge\GaugeFigures')
@use('App\Support\Show')
@php
    $typedMark = $gauge->source === 'typed';
    $sourceWords = match ($gauge->source) {
        'typed' => 'from your typed figure',
        'budget' => 'from this month\'s budget',
        default => $gauge->historyMonths < 6 ? 'from '.$gauge->historyMonths.' months' : null,
    };
@endphp
@if ($gauge->state === GaugeFigures::READY)
    <div class="gauge">
        <p class="gauge-number"><strong>{{ $gauge->months() }} months</strong><span>of essential spending{{ $sourceWords === null ? '' : ' ('.$sourceWords.')' }}</span></p>
        <div>
            @foreach (GaugeBar::drawings($gauge) as $size => $d)
                <div class="g-{{ $size }}">
                    <svg viewBox="0 0 {{ $d['w'] }} 40" aria-hidden="true" focusable="false">
                        <rect class="g-track" x="{{ $d['x'] }}" y="12" width="{{ $d['track'] }}" height="16" rx="2"></rect>
                        <rect class="g-fill" x="{{ $d['x'] }}" y="12" width="{{ $d['fill'] }}" height="16" rx="2"></rect>
                        @if ($d['target'] !== null)
                            <line class="g-target" x1="{{ $d['target'] }}" x2="{{ $d['target'] }}" y1="4" y2="36"></line>
                        @endif
                    </svg>
                </div>
            @endforeach
            <ol class="gauge-ticks" aria-hidden="true">
                @for ($m = 0; $m <= GaugeBar::scale($gauge); $m++)
                    <li>{{ $m }}</li>
                @endfor
            </ol>
            @if ($gauge->targetTenths !== null)
                <ul class="legend gauge-key" aria-hidden="true"><li><span class="swatch tick"></span>Target, {{ $gauge->targetTenths % 10 === 0 ? intdiv($gauge->targetTenths, 10) : GaugeFigures::tenths($gauge->targetTenths) }} months</li></ul>
            @endif
            <p class="gauge-line">
                @if ($gauge->targetAmount !== null)
                    {{ $gauge->belowTarget() ? 'Below' : 'At or above' }} your target of {{ $gauge->targetMonths !== null ? $gauge->targetMonths.' '.($gauge->targetMonths === 1 ? 'month' : 'months') : GaugeFigures::tenths($gauge->targetTenths).' months' }} ({{ $gauge->targetAmount->format() }}).
                @else
                    No target set: the gauge shows months covered only.
                @endif
                Emergency money {{ $gauge->money->format() }} ÷ {{ $gauge->monthly->format() }} a month{{ '' }}@if ($typedMark) <span class="typed-mark">typed by you</span>@endif, rounded down.
            </p>
        </div>
    </div>
@elseif ($gauge->state === GaugeFigures::NO_ESSENTIAL)
    <p><strong>No essential spending in the last {{ $gauge->source === 'history' ? $gauge->historyMonths.' months' : 'month' }}.</strong> With a monthly figure of {{ $gauge->monthly->format() }}, there is no number of months to show. <x-change-link href="{{ route('gauge.essential') }}">Check the essential categories</x-change-link></p>
@elseif ($gauge->state === GaugeFigures::SHORT_HISTORY)
    <p><strong>Keep needs 3 complete months of history.</strong> It has {{ $gauge->monthsAvailable }}. You can <a href="{{ route('gauge') }}">type a monthly figure</a> instead.</p>
@endif

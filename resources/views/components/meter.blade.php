{{-- A budget meter: spent against available (App\Support\Meter). Decorative; the figures beside it say the same. --}}
@props(['spent', 'available'])
<svg @class(['meter', 'over' => App\Support\Meter::over($spent, $available)]) viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="meter-track" width="100" height="6"></rect><rect class="meter-fill" width="{{ App\Support\Meter::width($spent, $available) }}" height="6"></rect></svg>

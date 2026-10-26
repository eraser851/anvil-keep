{{--
    Where the import flow is: choose a file, match (the columns of a CSV file or the
    accounts of an OFX or QFX file), review, done.
      at      1 to 4
      second  "Match the columns" or "Match the accounts"
--}}
@php
    $labels = ['Choose a file', $second ?? 'Match the columns', 'Review', 'Done'];
@endphp
<ol class="steps" aria-label="Import steps">
    @foreach ($labels as $index => $label)
        @if ($index + 1 < $at)
            <li class="done"><span class="visually-hidden">Done: </span>{{ $label }}</li>
        @elseif ($index + 1 === $at)
            <li aria-current="step">{{ $label }}</li>
        @else
            <li>{{ $label }}</li>
        @endif
    @endforeach
</ol>

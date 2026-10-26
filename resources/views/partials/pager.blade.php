{{--
    The foot of a long list: which rows are shown, and the next or previous page.
      total    how many rows there are
      page     this page, from 1
      perPage  rows a page
      what     words after the count, such as " in October 2026"
      latest   true to say "the latest 25" on the first page
      note     a sentence after the count (optional)
--}}
@php
    $from = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
    $to = min($total, $page * $perPage);
    $remaining = max(0, $total - $to);
    $next = min($perPage, $remaining);
@endphp
<div class="list-foot">
    <p class="muted small">
        @if ($page === 1 && $remaining > 0 && ($latest ?? false))
            Showing the latest {{ $to }} of {{ number_format($total) }}{{ $what }}.
        @elseif ($total <= $perPage && $page === 1)
            Showing all {{ number_format($total) }}{{ $what }}.
        @else
            Showing {{ number_format($from) }} to {{ number_format($to) }} of {{ number_format($total) }}{{ $what }}.
        @endif
        {{ $note ?? '' }}
    </p>
    <div class="cluster">
        @if ($page > 1)
            <a class="button secondary small" href="{{ request()->fullUrlWithQuery(['page' => $page - 1 === 1 ? null : $page - 1]) }}">Previous page</a>
        @endif
        @if ($remaining > 0)
            <a class="button secondary small" href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}">{{ ($latest ?? false) ? 'Next '.$next : 'Next page' }}</a>
        @endif
    </div>
</div>

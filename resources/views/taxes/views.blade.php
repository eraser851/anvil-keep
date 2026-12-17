{{--
    The Year tab's views (Keep 0.6; mockups year, medical, charitable): the overview, every
    medical item and every gift, for the year chosen.
      current  year, medical, charitable or none; year
--}}
<nav aria-label="Tax year views">
    <ul class="view-links">
        <li><a href="{{ route('taxes', ['year' => $year]) }}" @if ($current === 'year') aria-current="page" @endif>Overview</a></li>
        <li><a href="{{ route('taxes.medical', ['year' => $year]) }}" @if ($current === 'medical') aria-current="page" @endif>Medical</a></li>
        <li><a href="{{ route('taxes.charitable', ['year' => $year]) }}" @if ($current === 'charitable') aria-current="page" @endif>Charitable giving</a></li>
    </ul>
</nav>

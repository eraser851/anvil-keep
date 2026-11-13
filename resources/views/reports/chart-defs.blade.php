{{--
    The stripes money out is drawn with (Keep 0.3, WM9), once on a page with a chart:
    keep-hatch for a month, keep-hatch-light for the month that isn't over. Colored by
    the stylesheet (.hatch-bg, .hatch-line). The drawing itself shows nothing.
--}}
<svg class="chart-defs" aria-hidden="true" focusable="false" width="0" height="0">
    <defs>
        <pattern id="keep-hatch" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect class="hatch-bg" width="6" height="6"></rect><line class="hatch-line" x1="0" y1="0" x2="0" y2="6"></line></pattern>
        <pattern id="keep-hatch-light" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect class="hatch-bg" width="6" height="6"></rect><line class="hatch-line light" x1="0" y1="0" x2="0" y2="6"></line></pattern>
    </defs>
</svg>

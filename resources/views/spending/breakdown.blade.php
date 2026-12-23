{{--
    One side of a month's money in and out by category, largest first, each with a
    bar as long as its share of the largest (whole cents, no floating point).
      totals  list of App\Balances\CategoryTotal
      sum     the side's total
      side    "Money out" or "Money in"
--}}
@php
    $largest = $totals === [] ? 0 : max(array_map(static fn ($t) => abs($t->amount->minor()), $totals));
    $width = static function ($amount) use ($largest): string {
        if ($largest === 0) {
            return '0.0';
        }
        $tenths = intdiv(abs($amount->minor()) * 1000, $largest);

        return intdiv($tenths, 10).'.'.($tenths % 10);
    };
@endphp
<table class="breakdown">
    <caption class="visually-hidden">{{ $side }} by category, {{ $monthLabel }}</caption>
    <thead><tr><th scope="col">Category</th><th scope="col" class="numeric">{{ $side }}</th></tr></thead>
    <tbody>
        @forelse ($totals as $total)
            <tr>
                <td>
                    @if ($total->category === null)
                        <a href="{{ route('spending', array_filter(['category' => 'none', 'month' => $month, 'account' => $account?->id]) + $whoseQuery) }}">{{ $total->label() }}</a>
                    @else
                        {{ $total->label() }}
                    @endif
                    <svg class="bar" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="bar-track" width="100" height="6"></rect><rect class="bar-fill" width="{{ $width($total->amount) }}" height="6"></rect></svg>
                </td>
                <td class="numeric"><span class="amount">{{ $total->amount->format() }}</span></td>
            </tr>
        @empty
            <tr><td colspan="2" class="muted">None this month.</td></tr>
        @endforelse
    </tbody>
    <tfoot><tr><td>Total</td><td class="numeric"><span class="amount">{{ $sum->format() }}</span></td></tr></tfoot>
</table>

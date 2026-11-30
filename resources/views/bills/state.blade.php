{{-- An expected date's state: "Paid Oct 1" (with the amount when it differs, linked to what paid it), "Not seen yet" or "Due". --}}
@if ($entry['status'] === 'paid' && $entry['paid'] !== null)
    <a class="bill-state paid" href="{{ route('transactions.edit', $entry['paid']) }}">Paid {{ App\Support\Show::monthDay($entry['paid']->date) }}@if ($entry['paid']->amount_minor !== $entry['item']->amount_minor), {{ $entry['paid']->amount()->abs()->formatUnsigned() }}@endif</a>
@elseif ($entry['status'] === 'skipped')
    <span class="bill-state">Skipped</span>
@elseif ($entry['status'] === 'not seen yet')
    <span class="bill-state late">Not seen yet</span>
@else
    <span class="bill-state">Due</span>
@endif

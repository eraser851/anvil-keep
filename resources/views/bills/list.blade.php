{{--
    Bills as a table by date (the phone layout and the accessible view of the calendar).
      entries   list of {date, item, status, paid}
      caption   the table's caption
--}}
@use('App\Support\Show')
<div class="table-wrap">
    <table class="bill-list stack-table">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col">Date</th><th scope="col">Bill, subscription or paycheck</th><th scope="col" class="numeric">Expected</th><th scope="col">Status</th></tr></thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr>
                    <td data-label="Date"><time datetime="{{ Show::iso($entry['date']) }}">{{ Show::shortDay($entry['date']) }}</time></td>
                    <td class="row-lead" data-label="Item"><strong>{{ $entry['item']->name }}</strong> <span class="meta">{{ $entry['item']->kindLabel() }}</span></td>
                    <td class="numeric main-amount" data-label="Expected"><span class="amount">@include('bills.expected', ['item' => $entry['item']])</span></td>
                    <td data-label="Status">@include('bills.state', ['entry' => $entry])</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Nothing expected.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{--
    New transactions in the review (Keep 0.2, mockup questions VM14 and VM15): the tidy
    name with the bank's text under it, "by rule" beside what a rule sets, and a
    suggested transfer as a box that is never ticked.
      rows     list of App\Imports\PreviewRow
      caption  the table's caption
      notes    App\Imports\ReviewNotes::for(), by row number
--}}
@use('App\Support\Show')
<div class="table-wrap">
    <table class="txn-table stack-table">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col" class="col-date">Date</th><th scope="col">Payee, and the bank's text</th><th scope="col">Category</th><th scope="col" class="numeric">Amount</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                @php $note = $notes[$row->line()] ?? null; @endphp
                <tr>
                    <td data-label="Date"><time datetime="{{ $row->row->date }}">{{ Show::shortDay($row->row->date) }}</time></td>
                    <td data-label="Payee">
                        <span class="payee">{{ $note['payee'] ?? $row->row->bankText }}@if (($note['payee_rule'] ?? null) !== null) <span class="status neutral">by rule</span>@endif</span>
                        @if (($note['payee'] ?? null) !== $row->row->bankText)<span class="memo">{{ $row->row->bankText }}</span>@endif
                        @if ($row->row->memo !== null)<span class="memo">{{ $row->row->memo }}</span>@endif
                    </td>
                    <td data-label="Category">
                        @if (($note['transfer'] ?? null) !== null)
                            Transfer to {{ $note['transfer']->name }} <span class="status neutral">by rule</span>
                        @elseif (($note['category'] ?? null) !== null)
                            {{ $note['category']->label() }} <span class="status neutral">by rule</span>
                        @elseif (($note['suggestion'] ?? null) !== null)
                            @php $s = $note['suggestion']; @endphp
                            <label class="choice"><input type="checkbox" name="link[{{ $row->line() }}]" value="{{ $s->id }}" @checked(old('link.'.$row->line()) == $s->id)><span>Transfer: link with {{ $s->account->name }}'s {{ $s->amount()->formatSigned() }} on {{ Show::monthDay($s->date) }} <span class="help">Suggested: the same amount the other way{{ $s->date->format('Y-m-d') === $row->row->date ? ', the same day' : '' }}.</span></span></label>
                        @else
                            <span class="muted">Needs a category</span>
                        @endif
                    </td>
                    <td class="numeric" data-label="Amount"><span class="amount">{{ $row->row->amount->formatSigned() }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

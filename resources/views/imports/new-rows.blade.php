{{--
    New transactions in the review.
      rows     list of App\Imports\PreviewRow
      caption  the table's caption
--}}
@use('App\Support\Show')
<div class="table-wrap">
    <table class="stack-table">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead><tr><th scope="col">Date</th><th scope="col">Payee</th><th scope="col">Memo</th><th scope="col" class="numeric">Amount</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td><time datetime="{{ $row->row->date }}">{{ Show::shortDay($row->row->date) }}</time></td>
                    <td data-label="Payee"><span class="payee">{{ $row->row->bankText }}</span></td>
                    <td data-label="Memo">@if ($row->row->memo === null)<span class="muted">None</span>@else{{ $row->row->memo }}@endif</td>
                    <td class="numeric" data-label="Amount"><span class="amount">{{ $row->row->amount->formatSigned() }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

{{--
    One tagged item in a Taxes list (Keep 0.6; mockups medical, charitable): its date, its
    payee (the line's memo for a split line, and "Moved from" with the reason for an item
    moved into the year, Z5), its account, who tagged it and what was spent or given (Z21).
      item  a PurposeItems row; accounts; recipient  true to head the payee "Recipient";
      ref  its reference in the package's CSV (optional); document  the charitable row from
      PackageData, for the Document column (optional)
--}}
@use('App\Support\Show')
@use('App\Money\Money')
@php
    $by = match ($item->set_by) {
        'rule' => 'by rule',
        'category' => 'by category',
        default => 'by you',
    };
@endphp
<tr data-amount-minor="{{ $item->spent }}">
    @isset($ref)
        <td data-label="Reference" class="ref">{{ $ref }}</td>
    @endisset
    <td data-label="Date"><time datetime="{{ $item->date }}">{{ Show::shortDay($item->date) }}</time></td>
    <th scope="row" data-label="{{ ($recipient ?? false) ? 'Recipient' : 'Payee' }}">
        <a class="payee" href="{{ route('transactions.edit', $item->transaction_id) }}">{{ $item->payee }}</a>
        @if ($item->line !== null)
            <span class="memo">Split line{{ $item->line_memo !== null ? ': '.$item->line_memo : ' '.$item->line }}</span>
        @endif
        @if ($item->moved_from !== null)
            <span class="memo">Moved from {{ $item->moved_from }}: “{{ $item->moved_reason }}”</span>
        @endif
    </th>
    <td data-label="Account">{{ $accounts[$item->account_id] ?? '' }}</td>
    @unless ($recipient ?? false)
        <td data-label="Tagged">{{ $by }}</td>
    @endunless
    @isset($document)
        @include('taxes.document-cell', ['row' => $document])
    @endisset
    <td class="numeric main-amount" data-label="Amount"><span class="amount">{{ Money::ofMinor($item->spent)->format() }}</span></td>
</tr>

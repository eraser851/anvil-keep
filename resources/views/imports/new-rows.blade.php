{{--
    New transactions in the review (Keep 0.2, mockup questions VM14 and VM15): the tidy
    name with the bank's text under it, "by rule" beside what a rule sets, and a
    suggested transfer as a box that is never ticked. Keep 0.3: "The bank reused this id",
    "Looks like one you typed" as a box that is never ticked (W4), and why a rule's
    transfer can't be made (fix A.7).
      rows     list of App\Imports\PreviewRow
      caption  the table's caption
      notes    App\Imports\ReviewNotes::for(), by row number
      appCategories, appTransfers  for another app's file (Keep 0.3, W10): by row number, the
               category matched, and the account a transfer row can be marked with (WM20)
--}}
@use('App\Support\Show')
@php
    $appCategories = $appCategories ?? [];
    $appTransfers = $appTransfers ?? [];
@endphp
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
                        @if ($row->reason !== null)<span class="help">{{ $row->reason }}</span>@endif
                        @if ($row->typed !== null)
                            @php $t = $row->typed; @endphp
                            <label class="choice"><input type="checkbox" name="match[{{ $row->line() }}]" value="{{ $t->id }}" @checked((string) old('match.'.$row->line()) === (string) $t->id)><span>Looks like one you typed: {{ $t->payee }}, {{ $t->amount()->formatSigned() }} on {{ Show::monthDay($t->date) }} <span class="help">Tick to match them: yours keeps its payee, category and memo, and takes the bank's text and id. Nothing new is added.</span></span></label>
                        @endif
                    </td>
                    <td data-label="Category">
                        @php $app = $row->row->app; @endphp
                        @if ($app !== null && $app->transferTo !== null)
                            @if (isset($appTransfers[$row->line()]))
                                @php $to = $appTransfers[$row->line()]; @endphp
                                <label class="choice"><input type="checkbox" name="transfer[{{ $row->line() }}]" value="{{ $to->id }}" @checked((string) old('transfer.'.$row->line()) === (string) $to->id)><span>Transfer: mark it as one with {{ $to->name }} <span class="help">The file says it is a transfer {{ $row->row->amount->isNegative() ? 'to' : 'from' }} “{{ $app->transferTo }}”.</span></span></label>
                            @else
                                <span class="muted">Needs a category</span>
                                <span class="help">The file says it is a transfer with “{{ $app->transferTo }}”. Add an account of that name to mark it as one.</span>
                            @endif
                        @elseif ($app !== null && $app->lines !== null)
                            Split into {{ count($app->lines) }} lines
                        @elseif ($app !== null && ($appCategories[$row->line()] ?? null) !== null)
                            {{ $appCategories[$row->line()]->label() }}
                        @elseif (($note['transfer'] ?? null) !== null && ($note['transfer_problem'] ?? null) !== null)
                            <span class="muted">Needs a category</span>
                            <span class="help">The rule's transfer to {{ $note['transfer']->name }} isn't made: {{ $note['transfer_problem'] }}. The row is imported as it is.</span>
                        @elseif (($note['transfer'] ?? null) !== null)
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

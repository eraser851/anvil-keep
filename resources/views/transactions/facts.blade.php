{{--
    Where a transaction came from and what set its payee, category and tags: the end of its page's
    list of facts, in the form and in the page a viewer reads.
--}}
@use('App\Support\Show')
@use('App\Models\Transaction')
@php
    // "You" is whoever may change it; to a viewer (Keep 0.7) it was done by hand, by someone else.
    $you = Gate::allows('change-household') ? 'You' : 'By hand';
    $who = [
        Transaction::BY_BANK => 'The bank\'s text, as it came',
        Transaction::BY_TIDY => 'Tidy names, from the bank\'s text',
        Transaction::BY_YOU => $you,
    ];
    $tidy = $transaction->bank_text === null ? null : App\Payees\TidyNames::tidy($transaction->bank_text);
@endphp
@if ($transaction->bank_text !== null)
    <dt>From the bank</dt><dd>{{ $transaction->bank_text }}</dd>
    @if ($tidy !== null && $tidy !== '' && $tidy !== $transaction->bank_text)
        <dt>Tidy name</dt><dd>{{ $tidy }}</dd>
    @endif
    <dt>Payee set by</dt><dd>@if ($transaction->payeeSetBy() === Transaction::BY_RULE)The rule <q>{{ $transaction->payeeRule?->name ?? 'since deleted' }}</q>@else{{ $who[$transaction->payeeSetBy()] ?? $you }}@endif</dd>
@endif
@if ($transaction->categorySetBy() !== null)
    <dt>Category set by</dt><dd>@if ($transaction->categorySetBy() === Transaction::BY_RULE)The rule <q>{{ $transaction->categoryRule?->name ?? 'since deleted' }}</q>@else {{ $you }} @endif</dd>
@endif
@if ($tagging !== null && $tagging['facts'] !== [])
    <dt>Tags set by</dt><dd>{{ implode('; ', $tagging['facts']) }}</dd>
@endif
@if ($transaction->transfer_rule_id !== null)
    <dt>Transfer made by</dt><dd>The rule <q>{{ $transaction->transferRule?->name }}</q></dd>
@endif
@if ($transaction->isReconciled())
    <dt>Reconciled</dt><dd>On the statement of {{ Show::day($transaction->reconciled_on) }}@if ($transaction->reconciliation?->isChangedSince()), <span class="status chip accent">Changed since</span>@endif</dd>
@endif
@if ($transaction->isImported() && $transaction->import !== null)
    <dt>Imported</dt><dd>{{ Show::longMoment($transaction->import->imported_at) }}, from <a href="{{ route('imports.show', $transaction->import) }}">{{ $transaction->import->file_name }}</a>@if ($transaction->import_line !== null), row {{ $transaction->import_line }}@endif</dd>
@elseif ($transaction->source === Transaction::OTHER_SIDE)
    <dt>Added</dt><dd>By Keep, as the other side of a transfer</dd>
@else
    <dt>Added</dt><dd>By hand</dd>
@endif

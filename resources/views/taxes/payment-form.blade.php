@extends('anvil-ui::layouts.app')

{{--
    Record a payment, or change one (Keep 0.6, plan section C, Z12; mockups payment-record,
    payment-mismatch): the tax year it is for (its own field: a January payment for the year
    before counts in the year before), whom it was paid to, its kind, the period's label, a due
    date only as the person has it (Keep holds no calendar of tax dates), the date paid and the
    amount. Recorded from a tagged transaction or split line, it is linked to it, with its date
    and amount filled in; the amount must then equal that item's money out, and when it doesn't
    the error says by how much. Typed from a statement (?statement=1), it is withholding listed
    apart, linked to nothing. A copied period is recorded here too.
      payment, paidBy, transaction, out, links, statement, years, payees, kinds, history, values

    The confirmation or statement in the vault, if the person names one (0.6's step 7).
--}}

@use('App\Support\Show')

@php
    $waiting = $payment?->isWaiting() ?? false;
    $title = $statement ? 'Withholding from a statement' : ($payment === null ? 'Record a payment' : ($waiting ? 'Record the payment for '.$payment->period : 'Change a payment'));
@endphp

@section('title', $title)
@section('heading', 'Taxes')

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg narrow">
        @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['year' => 'p-tax-year', 'paid_to' => 'p-paid-to', 'kind' => 'p-kind', 'amount' => 'p-amount', 'from_statement' => null, 'form' => null]])

        <section class="panel stack" aria-labelledby="pf">
            <div class="panel-heading"><div><p class="eyebrow">{{ $statement ? 'Typed from a statement' : 'Estimated or with an extension' }}</p><h2 id="pf">{{ $title }}</h2></div></div>

            @if ($statement)
                <p>For withholding you have only on a statement, such as a wage statement, typed by hand. It is listed apart from the tagged paycheck lines, in no total with them, so nothing counts twice.</p>
            @elseif ($paidBy !== null)
                @php $rule = $links->firstWhere('set_by', 'rule')?->rule; @endphp
                <p class="notice info" role="note" data-linked>Linked to {{ $transaction->payee }}, {{ Show::shortDay($transaction->date) }}, {{ $paidBy->amount()->format() }} from {{ $transaction->account->name }}@if ($paidBy instanceof App\Models\TransactionSplit) (a split line{{ $paidBy->memo !== null ? ': '.$paidBy->memo : '' }})@endif.@if ($links->isNotEmpty()) Tagged {{ Show::list($links->map(fn ($l) => $l->tag->name)->unique()->all()) }}@if ($rule !== null) by the rule “{{ $rule->name }}”@endif.@endif @if ($payment === null || $waiting) Its date and amount are filled in.@endif</p>
            @else
                <p>Record it as you make it. To link it to the transaction that paid it, open that transaction and choose “Record as a payment”, or use the list of tagged money out on the Payments tab.</p>
            @endif

            <form class="stack-lg" method="post" action="{{ $payment === null ? route('taxes.payments.store') : route('taxes.payments.update', $payment) }}" novalidate>
                @csrf
                @if ($payment !== null)
                    @method('PUT')
                @endif
                @if ($paidBy instanceof App\Models\TransactionSplit)
                    <input type="hidden" name="line" value="{{ $paidBy->id }}">
                @elseif ($paidBy !== null)
                    <input type="hidden" name="transaction" value="{{ $paidBy->id }}">
                @endif
                @if ($statement)
                    <input type="hidden" name="from_statement" value="1">
                @endif

                <div class="form-grid">
                    <div class="field">
                        <label for="p-tax-year">Tax year it is for</label>
                        <select id="p-tax-year" name="year" aria-describedby="p-tax-year-help{{ $errors->has('year') ? ' p-tax-year-error' : '' }}" @error('year') aria-invalid="true" @enderror>
                            @foreach ($years as $choice)
                                <option value="{{ $choice }}" @selected($choice === $values['year'])>{{ $choice }}</option>
                            @endforeach
                        </select>
                        <p class="help" id="p-tax-year-help">Its own field, not the date paid: a January payment for the year before counts in the year before.</p>
                        @error('year')<p class="error" id="p-tax-year-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="p-paid-to">Paid to</label>
                        <select id="p-paid-to" name="paid_to" @error('paid_to') aria-invalid="true" aria-describedby="p-paid-to-error" @enderror>
                            @foreach ($payees as $choice)
                                <option value="{{ $choice }}" @selected($choice === $values['paid_to'])>{{ $choice }}</option>
                            @endforeach
                        </select>
                        @error('paid_to')<p class="error" id="p-paid-to-error">{{ $message }}</p>@enderror
                    </div>
                    @if ($statement)
                        <input type="hidden" name="kind" value="{{ App\Models\TaxPayment::OTHER }}">
                    @else
                        <div class="field">
                            <label for="p-kind">Kind</label>
                            <select id="p-kind" name="kind" @error('kind') aria-invalid="true" aria-describedby="p-kind-error" @enderror>
                                @foreach ($kinds as $value => $label)
                                    <option value="{{ $value }}" @selected($value === $values['kind'])>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('kind')<p class="error" id="p-kind-error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                </div>

                @unless ($statement)
                    <div class="form-grid">
                        <x-anvil-ui::field name="period" label="Period" :value="$values['period']" placeholder="4th quarter" optional autocomplete="off" maxlength="100" />
                        <x-anvil-ui::field name="due_on" label="Due on" type="date" :value="$values['due_on']" optional help="As you have it. Keep holds no calendar of tax dates." />
                        <x-anvil-ui::field name="paid_on" label="Paid on" type="date" :value="$values['paid_on']" />
                    </div>
                @endunless

                <div class="form-grid">
                    <div class="field">
                        <label for="p-amount">Amount</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="p-amount" name="amount" type="text" inputmode="decimal" value="{{ $values['amount'] }}" placeholder="0.00" autocomplete="off" @if ($out !== null) aria-describedby="p-amount-help{{ $errors->has('amount') ? ' p-amount-error' : '' }}" @elseif ($errors->has('amount')) aria-describedby="p-amount-error" @endif @error('amount') aria-invalid="true" @enderror></div>
                        @if ($out !== null)
                            <p class="help" id="p-amount-help">Must equal the linked {{ $paidBy instanceof App\Models\TransactionSplit ? 'line' : 'transaction' }}'s money out, {{ $out->format() }}.</p>
                        @endif
                        @error('amount')<p class="error" id="p-amount-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <x-anvil-ui::field name="note" label="Note" :value="$values['note']" optional autocomplete="off" maxlength="2000" />
                    @include('taxes.document-pick', ['documents' => $documents, 'value' => $values['document']])

                @if ($payment !== null && $payment->transaction_id !== null)
                    <label class="choice"><input type="checkbox" name="unlink" value="1" @checked(old('unlink'))><span>Unlink it from the transaction that paid it (the payment stays)</span></label>
                @endif

                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $statement ? 'Save the figure' : ($payment === null || $waiting ? 'Record the payment' : 'Save changes') }}</button>
                    <a class="button secondary" href="{{ route('taxes.payments', ['year' => $payment?->tax_year ?? $values['year']]) }}">Cancel</a>
                </div>
            </form>
        </section>

        @if ($payment !== null)
            <section class="panel stack" aria-labelledby="p-remove">
                <h2 id="p-remove">{{ $waiting ? 'Remove this period' : 'Remove it' }}</h2>
                <p>It leaves the payments of {{ $payment->tax_year }}. A transaction it was linked to is unchanged, and the history keeps it.</p>
                <form method="post" action="{{ route('taxes.payments.destroy', $payment) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">{{ $waiting ? 'Remove this period' : 'Remove this payment' }}</button>
                </form>
            </section>
            @include('investments.history', ['history' => $history, 'what' => 'this payment'])
        @endif
    </div>
@endsection

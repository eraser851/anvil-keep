@extends('anvil-ui::layouts.app')

{{--
    Rebalancing a split after its amount changed (Keep 0.2, plan decision V4; mockup
    question VM11): the difference goes to the largest line, chosen in advance; the
    other choices are another line, a new line that needs a category, or by hand.
    Nothing is saved until the lines add up.
--}}

@use('App\Money\AmountEntry')
@use('App\Support\Show')

@section('title', $transaction->payee)
@section('heading', $transaction->payee)

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), $transaction->account->name => route('accounts.show', $transaction->account), $transaction->payee => route('transactions.edit', $transaction), 'New amount' => null]" />
@endsection

@section('content')
    @php
        $was = $transaction->amount()->abs();
        $now = $new->abs();
        $gap = $now->minus($was);
        $short = $gap->isPositive();
        $choice = old('rebalance', 'line-'.$largest);
    @endphp
    <div class="stack-lg">
        @include('partials.status')

        <div class="notice warning" role="status"><strong>The amount changed from {{ $was->format() }} to {{ $now->format() }}.</strong><p>The {{ Show::count($transaction->splits->count(), 'line') }} still add up to {{ $was->format() }}: {{ $gap->abs()->format() }} {{ $short ? 'short' : 'over' }}. Choose where the difference goes before saving.</p></div>

        <section class="panel" aria-label="The transaction">
            <form class="stack-lg" method="post" action="{{ route('transactions.rebalance.store', $transaction) }}" novalidate>
                @csrf
                <input type="hidden" name="direction" value="{{ $new->isNegative() ? AmountEntry::OUT : AmountEntry::IN }}">
                @if ($reconciledOk)
                    {{-- "Change it anyway" was chosen on the transaction's own form. --}}
                    <input type="hidden" name="reconciled_ok" value="1">
                @endif
                <div class="field narrow-field">
                    <label for="t-amount">Amount, {{ $new->isNegative() ? 'money out' : 'money in' }}</label>
                    <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="t-amount" name="amount" type="text" inputmode="decimal" value="{{ old('amount', $now->toPlainString()) }}" autocomplete="off" aria-describedby="t-amount-was{{ $errors->has('amount') ? ' t-amount-error' : '' }}" @error('amount') aria-invalid="true" @enderror></div>
                    <p class="help" id="t-amount-was">Was {{ $was->format() }}.</p>
                    @error('amount')<p class="error" id="t-amount-error">{{ $message }}</p>@enderror
                </div>

                <fieldset class="stack-sm">
                    <legend>Put the {{ $gap->abs()->format() }}</legend>
                    <div class="choice-stack rebalance">
                        @foreach ($transaction->splits as $i => $line)
                            @php $becomes = $line->amount()->abs()->plus($line->amount()->isNegative() === $new->isNegative() ? $gap : $gap->negated()); @endphp
                            <label class="choice"><input type="radio" name="rebalance" value="line-{{ $i }}" @checked($choice === 'line-'.$i)><span>On {{ $line->category?->label() ?? 'the line that needs a category' }}@if ($i === $largest), the largest line @endif <span class="help">It becomes {{ $becomes->format() }}.</span></span></label>
                        @endforeach
                        <label class="choice"><input type="radio" name="rebalance" value="new" @checked($choice === 'new')><span>On a new line that needs a category</span></label>
                        <label class="choice"><input type="radio" name="rebalance" value="hand" @checked($choice === 'hand')><span>I'll change the lines myself <span class="help">Below; they must add up to {{ $now->format() }}.</span></span></label>
                    </div>
                </fieldset>

                <div class="stack">
                    <h2 class="small">The lines now</h2>
                    @include('transactions.split-lines', ['rows' => $rows, 'categories' => $categories, 'total' => $new, 'out' => $new->isNegative(), 'fixed' => true])
                </div>

                <div class="form-actions">
                    <button type="submit" class="button primary">Rebalance and save</button>
                    <a class="button secondary" href="{{ route('transactions.edit', $transaction) }}">Cancel</a>
                </div>
            </form>
        </section>
    </div>
@endsection

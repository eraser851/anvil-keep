@extends('anvil-ui::layouts.app')

{{--
    Your target for a tax year and payee (Keep 0.6, plan section C, Z12; mockup payments): a
    figure the person types, from a preparer or their own working, with a note. Keep never
    suggests one; the Payments tab shows "Paid less your target", a subtraction.
      year, paidTo, target, history, values
--}}

@section('title', 'Your target for '.$year)
@section('eyebrow', 'Taxes')
@section('heading', 'Your target for '.$year)

@section('content')
    @include('taxes.tabs')

    <div class="stack-lg narrow">
        @include('anvil-ui::partials.error-summary', ['title' => 'There is a problem.', 'fields' => ['amount' => 'field-amount']])

        <section class="panel stack" aria-labelledby="tf">
            <div class="panel-heading"><div><p class="eyebrow">{{ $paidTo }}</p><h2 id="tf">{{ $target === null ? 'Type your target' : 'Change your target' }}</h2></div></div>
            <p>A figure you have, such as one from your preparer. Keep never suggests a target; the Payments tab shows what was paid less it, a subtraction and nothing more.</p>
            <form class="stack-lg" method="post" action="{{ route('taxes.payments.target.store') }}" novalidate>
                @csrf
                <input type="hidden" name="year" value="{{ $year }}">
                <input type="hidden" name="paid_to" value="{{ $paidTo }}">
                <div class="form-grid">
                    <div class="field">
                        <label for="field-amount">Your target</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="field-amount" name="amount" type="text" inputmode="decimal" value="{{ $values['amount'] }}" placeholder="0.00" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="field-amount-error" @enderror></div>
                        @error('amount')<p class="error" id="field-amount-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <x-anvil-ui::field name="note" label="Note" :value="$values['note']" optional placeholder="From my preparer" autocomplete="off" maxlength="2000" />
                <div class="form-actions">
                    <button type="submit" class="button primary">Save the target</button>
                    <a class="button secondary" href="{{ route('taxes.payments', ['year' => $year]) }}">Cancel</a>
                </div>
            </form>
        </section>

        @if ($target !== null)
            <section class="panel stack" aria-labelledby="t-remove">
                <h2 id="t-remove">Take it away</h2>
                <p>The payments stay; the Payments tab shows no target for {{ $year }}, {{ $paidTo }}. The history keeps it.</p>
                <form method="post" action="{{ route('taxes.payments.target.destroy', $target) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Take away the target</button>
                </form>
            </section>
            @include('investments.history', ['history' => $history, 'what' => 'this target'])
        @endif
    </div>
@endsection

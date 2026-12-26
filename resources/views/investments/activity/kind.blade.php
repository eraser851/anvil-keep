@extends('anvil-ui::layouts.app')

@use('App\Invest\ActivityForm')

{{-- Adding investment activity, step 1 (Keep 0.5, mockup YM9): what happened. The form then asks only for what that kind needs. --}}

@section('title', 'Add activity')
@section('heading', 'Add activity')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), 'Step 1 of 2' => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg form-narrow">
        @include('partials.status')

        @if (! $hasAccounts)
            <div class="notice info" role="note"><strong>First, an investment account</strong>Investment activity goes in a brokerage, retirement, crypto exchange or crypto wallet account. <a href="{{ route('accounts.create') }}">Add one</a>, or change an account's kind on its edit page.</div>
        @endif

        <form method="get" action="{{ route('plan.investments.activity.create') }}" class="stack">
            @if ($account !== null && $account !== '')
                <input type="hidden" name="account" value="{{ $account }}">
            @endif
            <fieldset class="kind-list">
                <legend>What happened? <span class="muted">Choose one; the form then asks only for what it needs.</span></legend>
                @foreach ($kinds as $k)
                    <label for="k-{{ $k }}"><input id="k-{{ $k }}" type="radio" name="kind" value="{{ $k }}" @checked($loop->first)><strong>{{ ActivityForm::title($k) }}</strong><span class="muted">{{ ActivityForm::lead($k) }}</span></label>
                @endforeach
            </fieldset>
            <div class="form-actions">
                <button type="submit" class="button primary">Next</button>
                <a href="{{ route('plan.investments.activity') }}">Cancel</a>
            </div>
        </form>
        <p class="muted small">A security or coin that is not in the lists yet? <a href="{{ route('plan.investments.securities.create') }}">Add it first</a>. Have your broker's or exchange's activity file? <a href="{{ route('plan.investments.activity.import') }}">Import it</a>.</p>
    </div>
    @include('partials.advice-foot')
@endsection

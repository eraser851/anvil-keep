@extends('anvil-ui::layouts.app')

{{--
    Importing activity, step 1 (Keep 0.5, plan section G and step 10): the investment account
    and its activity file. Nothing is added before the review's button.
      accounts  the investment accounts; account  the one chosen; maxKb  the biggest file
--}}

@section('title', 'Import activity')
@section('heading', 'Import activity')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), 'Import, step 1 of 3' => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')
        @if ($accounts->isEmpty())
            <x-empty-state illustration="accounts" title="No investment accounts yet">
                An activity file goes into a brokerage, retirement, crypto exchange or crypto wallet account. Add one, or change an account's kind on its edit page.
                <x-slot:actions>
                    <a class="button primary" href="{{ route('accounts.create') }}">Add an account</a>
                </x-slot:actions>
            </x-empty-state>
        @else
            <div class="page-grid">
                <section class="panel" aria-label="The file">
                    <form class="stack-lg" method="post" action="{{ route('plan.investments.activity.import.upload') }}" enctype="multipart/form-data" novalidate>
                        @csrf
                        @include('investments.select', ['name' => 'account', 'label' => 'Account', 'options' => $accounts->mapWithKeys(fn ($a) => [$a->id => $a->name])->all(), 'selected' => $account, 'placeholder' => 'Choose an account', 'help' => 'The investment account the file\'s activity is in. Its columns and actions are remembered for it.'])
                        <div class="field">
                            <label for="ia-file">File</label>
                            <input id="ia-file" name="file" type="file" accept=".csv,.txt" aria-describedby="ia-file-help{{ $errors->has('file') ? ' ia-file-error' : '' }}" @error('file') aria-invalid="true" @enderror>
                            <p class="help" id="ia-file-help">Your broker's or exchange's activity (or transactions) export, as a CSV file. Keep reads it on this computer; nothing is sent anywhere.</p>
                            @error('file')
                                <p class="error" id="ia-file-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="button primary">Continue</button>
                            <a class="button secondary" href="{{ route('plan.investments.activity') }}">Cancel</a>
                        </div>
                    </form>
                </section>
                <aside class="panel stack" aria-labelledby="ia-help-title">
                    <h2 id="ia-help-title">What happens next</h2>
                    <p>Keep matches the file's columns and says what each of its actions is ("Reinvestment" is a reinvested dividend), and remembers both for this account. Then it shows every row before anything is added: what it becomes, and why any row is left out.</p>
                    <p>A symbol is matched to the security that had it on the row's day. Keep doesn't add securities from a file: <a href="{{ route('plan.investments.securities.create') }}">add the security</a> first if a symbol is new.</p>
                    <p>Opening positions, splits and symbol changes are typed by hand: an activity file has no column for them.</p>
                </aside>
            </div>
        @endif
    </div>
    @include('partials.advice-foot')
@endsection

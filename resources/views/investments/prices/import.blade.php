@extends('anvil-ui::layouts.app')

{{--
    Importing prices, step 1 (Keep 0.5, plan section F and step 9): a price file (date, symbol,
    price) or a broker's positions file (symbol, quantity, price or value), and for a positions
    file the account and the day it is for. Nothing is changed before the preview's button.
      kind  "prices" or "positions"; accounts  the investment accounts; account, date  chosen
--}}

@section('title', 'Import prices')
@section('heading', 'Import prices')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Prices' => route('plan.investments.prices'), 'Import' => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')
        <div class="page-grid">
            <section class="panel" aria-label="The file">
                <form class="stack-lg" method="post" action="{{ route('plan.investments.prices.import.upload') }}" enctype="multipart/form-data" novalidate>
                    @csrf
                    <fieldset class="preset-list">
                        <legend>What the file holds</legend>
                        <label class="preset"><input type="radio" name="kind" value="prices" @checked($kind === 'prices')> <strong>Prices</strong><span class="muted">A date, a symbol and a price on each row, for any of your securities.</span></label>
                        <label class="preset"><input type="radio" name="kind" value="positions" @checked($kind === 'positions')> <strong>Positions</strong><span class="muted">Your broker's positions or holdings export for one account: a symbol, a quantity, and a price or a value on each row. It sets those prices and checks the quantities against Keep's; it never changes your activity.</span></label>
                    </fieldset>
                    <div class="field">
                        <label for="pi-file">File</label>
                        <input id="pi-file" name="file" type="file" accept=".csv,.txt" aria-describedby="pi-file-help{{ $errors->has('file') ? ' pi-file-error' : '' }}" @error('file') aria-invalid="true" @enderror>
                        <p class="help" id="pi-file-help">A CSV file. Keep reads it on this computer; nothing is sent anywhere, and no price is looked up on the internet.</p>
                        @error('file')
                            <p class="error" id="pi-file-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="form-grid">
                        @include('investments.select', ['name' => 'account', 'label' => 'Account, for a positions file', 'options' => $accounts->mapWithKeys(fn ($a) => [$a->id => $a->name])->all(), 'selected' => $account, 'placeholder' => 'Choose an account', 'help' => 'The investment account the positions are in.'])
                        <x-anvil-ui::field name="date" label="As of, for a positions file" type="date" :value="$date" help="The day the positions are for: their prices are set for this day, and Keep's quantities are those at its end." />
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="button primary">Continue</button>
                        <a class="button secondary" href="{{ route('plan.investments.prices') }}">Cancel</a>
                    </div>
                </form>
            </section>
            <aside class="panel stack" aria-labelledby="pi-help-title">
                <h2 id="pi-help-title">What happens next</h2>
                <p>Keep matches the file's columns (and remembers them for the next file like it), then shows every row before anything changes: the prices it adds, any it replaces, and the rows it skips, with the reason.</p>
                <p>A symbol is matched to the security that had it on the row's day. A symbol Keep doesn't know is listed and skipped: <a href="{{ route('plan.investments.securities.create') }}">add the security</a> first if you hold it.</p>
                <p>A day keeps one price per security. A file's price for a day that has a different one replaces it, and the preview lists each one.</p>
            </aside>
        </div>
    </div>
    @include('partials.advice-foot')
@endsection

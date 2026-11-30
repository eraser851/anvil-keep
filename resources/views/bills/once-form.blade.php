@extends('anvil-ui::layouts.app')

{{--
    Adding or changing a one-time expected item (Keep 0.4, X9): a date, an account, an
    amount in or out, a name, a category or the account a transfer goes to. Cash flow
    counts it on its date until it is linked to what paid it.
--}}

@section('title', $item === null ? 'Add a one-time item' : $item->name)
@section('heading', $item === null ? 'Add a one-time item' : $item->name)

@section('eyebrow')
    <x-crumbs :trail="['Budget' => route('budget'), 'Bills' => route('bills.index'), ($item === null ? 'Add a one-time item' : $item->name) => null]" />
@endsection

@section('content')
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel" aria-label="{{ $item === null ? 'The new one-time item' : $item->name }}">
            <form class="stack-lg" method="post" action="{{ $item === null ? route('planned.store') : route('planned.update', $item) }}" novalidate>
                @csrf
                @if ($item !== null)
                    @method('PUT')
                @endif

                <x-anvil-ui::field name="name" label="Name" :value="$values['name']" placeholder="Car registration, School trip" autocomplete="off" maxlength="100" required />

                <div class="form-grid">
                    <x-anvil-ui::field name="date" label="Date expected" type="date" :value="$values['date']" required />
                    <div class="field">
                        <label for="o-account">Account</label>
                        <select id="o-account" name="account" @error('account') aria-invalid="true" aria-describedby="o-account-error" @enderror>
                            @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['account']])
                        </select>
                        @error('account')<p class="error" id="o-account-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="o-amount">Amount</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="o-amount" name="amount" type="text" inputmode="decimal" value="{{ $values['amount'] }}" placeholder="0.00" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="o-amount-error" @enderror></div>
                        @error('amount')<p class="error" id="o-amount-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                <fieldset class="inline-choices">
                    <legend>Which way</legend>
                    <label class="choice"><input type="radio" name="direction" value="out" @checked($values['direction'] === 'out')><span>Money out</span></label>
                    <label class="choice"><input type="radio" name="direction" value="in" @checked($values['direction'] === 'in')><span>Money in</span></label>
                </fieldset>

                <div class="form-grid">
                    <div class="field">
                        <label for="o-category">Category <span class="muted">(optional)</span></label>
                        <select id="o-category" name="category">
                            <option value="">None</option>
                            @include('partials.category-options', ['categories' => $categories, 'selected' => $values['category']])
                        </select>
                    </div>
                    <div class="field">
                        <label for="o-transfer">Transfer to <span class="muted">(transfers only)</span></label>
                        <select id="o-transfer" name="transfer">
                            <option value="">Not a transfer</option>
                            @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['transfer']])
                        </select>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $item === null ? 'Add it' : 'Save changes' }}</button>
                    <a class="button secondary" href="{{ route('bills.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        @if ($item !== null)
            <section class="panel stack" aria-labelledby="more-title">
                <h2 id="more-title">Other changes</h2>
                <form method="post" action="{{ route('planned.destroy', $item) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Delete it</button>
                </form>
            </section>
        @endif
    </div>
@endsection

@extends('anvil-ui::layouts.app')

{{--
    Adding a bill, a subscription, income or a regular transfer by hand, or changing one
    (Keep 0.2, plan decisions V8 and V10; mockup question VM5: a regular transfer is shown
    on the calendar as a transfer and never counted as spending).
--}}

@use('App\Recurring\Rhythm')
@use('App\Support\Show')

@section('title', $item === null ? 'Add a bill' : $item->name)
@section('heading', $item === null ? 'Add a bill' : $item->name)

@section('eyebrow')
    <x-crumbs :trail="['Budget' => route('budget'), 'Bills' => route('bills.index'), ($item === null ? 'Add one' : $item->name) => null]" />
@endsection

@section('content')
    <div class="stack-lg narrow">
        @include('partials.status')

        @if ($payFor !== null)
            <p class="lead">From cash flow: {{ $payFor->name }} has no payment item, so what it owes isn't in the projection.</p>
        @endif

        <section class="panel" aria-label="{{ $item === null ? 'The new bill' : $item->name }}">
            <form class="stack-lg" method="post" action="{{ $item === null ? route('bills.store') : route('bills.update', $item) }}" novalidate>
                @csrf
                @if ($item !== null)
                    @method('PUT')
                @endif

                <x-anvil-ui::field name="name" label="Name" :value="$values['name']" placeholder="Netflix, Rent, Car loan" autocomplete="off" maxlength="100" required />

                <fieldset class="stack-sm">
                    <legend>What it is</legend>
                    <div class="choice-row">
                        @foreach (['bill' => 'A bill', 'subscription' => 'A subscription', 'income' => 'Income', 'transfer' => 'A transfer to another account'] as $value => $label)
                            <label class="choice"><input type="radio" name="kind" value="{{ $value }}" @checked(($item?->isTransfer() ? 'transfer' : $values['kind']) === $value)><span>{{ $label }}</span></label>
                        @endforeach
                    </div>
                    <p class="help">A transfer (a card's autopay, a loan payment) is shown on the calendar and never counted as spending.</p>
                </fieldset>

                <div class="form-grid">
                    <div class="field">
                        <label for="b-account">Account</label>
                        <select id="b-account" name="account" aria-describedby="b-account-help{{ $errors->has('account') ? ' b-account-error' : '' }}" @error('account') aria-invalid="true" @enderror>
                            @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['account']])
                        </select>
                        <p class="help" id="b-account-help">Where it is paid from, or into.</p>
                        @error('account')<p class="error" id="b-account-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="b-transfer">Transfer to <span class="muted">(transfers only)</span></label>
                        <select id="b-transfer" name="transfer" @error('transfer') aria-invalid="true" aria-describedby="b-transfer-error" @enderror>
                            <option value="">Not a transfer</option>
                            @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['transfer']])
                        </select>
                        @error('transfer')<p class="error" id="b-transfer-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="b-category">Category</label>
                        <select id="b-category" name="category">
                            <option value="">None</option>
                            @include('partials.category-options', ['categories' => $categories, 'selected' => $values['category']])
                        </select>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="b-rhythm">How often</label>
                        <select id="b-rhythm" name="rhythm">
                            @foreach (Rhythm::cases() as $rhythm)
                                <option value="{{ $rhythm->value }}" @selected($values['rhythm'] === $rhythm->value)>{{ $rhythm->choice() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="b-amount">Amount</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="b-amount" name="amount" type="text" inputmode="decimal" value="{{ $values['amount'] }}" placeholder="0.00" autocomplete="off" @error('amount') aria-invalid="true" aria-describedby="b-amount-error" @enderror></div>
                        @error('amount')<p class="error" id="b-amount-error">{{ $message }}</p>@enderror
                        <label class="choice"><input type="checkbox" name="about" value="1" @checked($values['about'])><span>About: the amount varies</span></label>
                    </div>
                    <x-anvil-ui::field name="next" label="Next date" type="date" :value="$values['next']" :help="$reference !== null && $reference['due_day'] !== null ? $payFor->name.'\'s due day is the '.App\Support\DateOnly::parse($reference['next_due'])->format('jS').', from its terms.' : null" required />
                    <x-anvil-ui::field name="ends_on" label="Ends on" type="date" :optional="true" :value="$values['ends_on']" help="Nothing is expected after this day. Empty: it doesn't end." />
                </div>
                @if ($reference !== null)
                    <p class="help">For reference: {{ $payFor->name }} owes {{ $reference['owed']->format() }} today{{ '' }}@if ($reference['minimum'] !== null); the minimum worked out from its terms for {{ App\Support\Month::name($reference['month']) }} is {{ $reference['minimum']->format() }}@endif. The amount is yours to enter.</p>
                @endif

                <x-anvil-ui::field name="payee" label="Payee, as your transactions show it" :optional="true" :value="$values['payee']" placeholder="The name, if blank" help="Keep marks a date paid when a transaction to this payee comes within 5 days." autocomplete="off" maxlength="255" />

                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $item === null ? 'Add it' : 'Save changes' }}</button>
                    <a class="button secondary" href="{{ route('bills.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        @if ($item !== null)
            <section class="panel stack" aria-labelledby="more-title">
                <h2 id="more-title">Other changes</h2>
                @if ($item->kind === App\Models\RecurringItem::SUBSCRIPTION)
                    <form method="post" action="{{ route('bills.review', $item) }}">
                        @csrf
                        <input type="hidden" name="review" value="{{ $item->review ? '0' : '1' }}">
                        <button type="submit" class="button secondary">{{ $item->review ? 'Take off the Review flag' : 'Flag it for review' }}</button>
                    </form>
                @endif
                <div class="form-actions">
                    @if ($item->isActive())
                        <form method="post" action="{{ route('bills.cancel', $item) }}">
                            @csrf
                            <button type="submit" class="button secondary">Mark as cancelled</button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('bills.destroy', $item) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="button danger">Delete it</button>
                    </form>
                </div>
                <p class="muted small">Cancelled, it stays in the list and is no longer expected. Deleted, it goes; its payments stay as they are.</p>
            </section>
        @endif
    </div>
@endsection

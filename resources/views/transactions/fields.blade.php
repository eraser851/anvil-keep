{{--
    The fields of a transaction's form (adding one, editing one).
      values      account, date, direction, amount, payee, category, memo
      accounts    the accounts to choose from
      categories  the choosable categories
      current     the category the transaction has now (editing), or null
      transfer    true when the transaction is a side of a transfer: it takes no category
      split       true when the category is in split lines instead (Keep 0.2): no category field
--}}
@use('App\Money\AmountEntry')
@php
    $current = $current ?? null;
    $transfer = $transfer ?? false;
    $split = $split ?? false;
@endphp
<div class="form-grid">
    <div class="field">
        <label for="t-account">Account</label>
        <select id="t-account" name="account" @error('account') aria-invalid="true" aria-describedby="t-account-error" @enderror>
            @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['account']])
        </select>
        @error('account')
            <p class="error" id="t-account-error">{{ $message }}</p>
        @enderror
    </div>
    <x-anvil-ui::field name="date" label="Date" type="date" :value="$values['date']" required />
</div>

<fieldset class="stack-sm" @error('direction') aria-describedby="t-direction-error" @enderror>
    <legend>Money in or out</legend>
    <div class="choice-row">
        <label class="choice"><input type="radio" name="direction" value="{{ AmountEntry::OUT }}" @checked($values['direction'] === AmountEntry::OUT)><span>Money out</span></label>
        <label class="choice"><input type="radio" name="direction" value="{{ AmountEntry::IN }}" @checked($values['direction'] === AmountEntry::IN)><span>Money in</span></label>
    </div>
    @error('direction')
        <p class="error" id="t-direction-error">{{ $message }}</p>
    @enderror
</fieldset>

<div class="form-grid">
    <div class="field">
        <label for="t-amount">Amount</label>
        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="t-amount" name="amount" type="text" value="{{ $values['amount'] }}" placeholder="0.00" aria-describedby="t-amount-help{{ $errors->has('amount') ? ' t-amount-error' : '' }}" inputmode="decimal" autocomplete="off" @error('amount') aria-invalid="true" @enderror></div>
        <p class="help" id="t-amount-help">A minus sign typed here also means money out.@if ($transfer) Changing it changes the other side of the transfer too.@endif</p>
        @error('amount')
            <p class="error" id="t-amount-error">{{ $message }}</p>
        @enderror
    </div>
    <x-anvil-ui::field name="payee" label="Payee" :value="$values['payee']" placeholder="Who you paid, or who paid you" autocomplete="off" maxlength="255" required />
    @if ($split)
        {{-- The categories are in the split lines below. --}}
    @elseif ($transfer)
        <div class="field">
            <p class="field-label">Category</p>
            <p><span class="status neutral chip">Transfer</span></p>
            <p class="help">A transfer between your accounts takes no category. Unlink it to give it one.</p>
        </div>
    @else
        <div class="field">
            <label for="t-category">Category</label>
            <select id="t-category" name="category" aria-describedby="t-category-help{{ $errors->has('category') ? ' t-category-error' : '' }}" @error('category') aria-invalid="true" @enderror>
                <option value="" @selected($values['category'] === null || $values['category'] === '')>Leave it for later</option>
                @include('partials.category-options', ['categories' => $categories, 'selected' => $values['category'], 'current' => $current])
            </select>
            <p class="help" id="t-category-help">Left for later, it counts under Needs a category.</p>
            @error('category')
                <p class="error" id="t-category-error">{{ $message }}</p>
            @enderror
        </div>
    @endif
    <x-anvil-ui::field name="memo" label="Memo" :optional="true" :value="$values['memo']" autocomplete="off" maxlength="2000" />
</div>

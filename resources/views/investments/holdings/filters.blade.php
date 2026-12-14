{{--
    "Values on" a day and the account (Keep 0.5, plan step 11, mockups YM1 and YM36), as a
    form that reads the address. A day that isn't real comes back with its error under the field.
      action  the page's address; date  YYYY-MM-DD; account  the account id or null; accounts  Holdings::accounts()
--}}
<form class="controls" method="get" action="{{ $action }}" novalidate>
    <x-anvil-ui::field name="date" label="Values on" type="date" :value="old('date', $date)" />
    <div class="field">
        <label for="hf-account">Account</label>
        <select id="hf-account" name="account">
            <option value="">Every investment account</option>
            @foreach ($accounts as $a)
                <option value="{{ $a->id }}" @selected($account === $a->id)>{{ $a->name }}</option>
            @endforeach
        </select>
    </div>
    <button type="submit" class="button secondary">Show</button>
</form>

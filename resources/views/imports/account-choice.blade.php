{{--
    For one account of an OFX or QFX file: which of your accounts it goes into, or a
    new account from the file, or skip it (mockup question KM11), and whether to
    remember the bank's ids for it.
      position    the statement's place in the file
      statement   App\Imports\StatementPreview
      accounts    every account
      kinds       App\Accounts\AccountKind cases
      selected    the choice so far: "" (as matched), an account id, "new" or "skip"
      matched     true when it is matched already, so "" keeps it as it is
      newDetails  the name and kind typed for a new account
      remember    whether to remember the ids
--}}
@php
    $suggested = $statement->suggestion;
@endphp
<div class="stack">
    <div class="form-grid">
        <div class="field">
            <label for="ofx-{{ $position }}-account">Into which account</label>
            <select id="ofx-{{ $position }}-account" name="account[{{ $position }}]" @if ($statement->suggestionReason !== null) aria-describedby="ofx-{{ $position }}-help" @endif>
                @if ($matched)
                    <option value="" @selected($selected === '')>As it is now</option>
                @else
                    <option value="" @selected($selected === '')>Choose an account</option>
                @endif
                @include('partials.account-options', ['accounts' => $accounts->filter(fn ($a) => ! $a->isArchived()), 'selected' => ctype_digit($selected) ? $selected : null])
                <option value="new" @selected($selected === 'new')>Add a new account from this file</option>
                <option value="skip" @selected($selected === 'skip')>Skip it</option>
            </select>
            @if ($statement->suggestionReason !== null)
                <p class="help" id="ofx-{{ $position }}-help">{{ $statement->suggestionReason }}</p>
            @endif
        </div>
    </div>

    <label class="choice"><input type="checkbox" name="remember[{{ $position }}]" value="1" @checked($remember)><span>Remember these ids for the account chosen<span class="help">Next time, a file from this account is matched without asking.</span></span></label>

    <fieldset class="stack-sm">
        <legend>If you add a new account from this file</legend>
        <div class="form-grid">
            <div class="field">
                <label for="ofx-{{ $position }}-name">Name <span class="muted">(optional)</span></label>
                <input id="ofx-{{ $position }}-name" name="new_name[{{ $position }}]" type="text" value="{{ $newDetails['name'] ?? '' }}" maxlength="100" autocomplete="off" placeholder="Keep names it after the bank and the kind">
            </div>
            <div class="field">
                <label for="ofx-{{ $position }}-kind">Kind</label>
                <select id="ofx-{{ $position }}-kind" name="new_kind[{{ $position }}]">
                    <option value="">As the file says</option>
                    @foreach ($kinds as $kind)
                        <option value="{{ $kind->value }}" @selected(($newDetails['kind'] ?? '') === $kind->value)>{{ $kind->label() }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </fieldset>
</div>

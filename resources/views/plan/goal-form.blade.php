@extends('anvil-ui::layouts.app')

{{--
    Adding or changing a goal (Keep 0.4, X2 to X4; mockup XM9): its name, target and
    optional date, where its money is (one of three), the account, the day it starts,
    and whether it is the emergency fund, whose target can be months of essentials.
--}}

@use('App\Models\Goal')

@section('title', $goal === null ? 'Add a goal' : 'Change '.$goal->name)
@section('eyebrow', 'Plan')
@section('heading', $goal === null ? 'Add a goal' : $goal->name)

@section('content')
    @include('plan.tabs')

    <div class="stack-lg form-narrow">
        @include('partials.status')

        <section class="panel" aria-label="{{ $goal === null ? 'The new goal' : $goal->name }}">
            <form class="stack-lg" method="post" action="{{ $goal === null ? route('goals.store') : route('goals.update', $goal) }}" novalidate>
                @csrf
                @if ($goal !== null)
                    @method('PUT')
                @endif

                <x-anvil-ui::field name="name" label="Name" :value="$values['name']" placeholder="Trip, New laptop" autocomplete="off" maxlength="100" required />

                <div class="form-grid">
                    <div class="field">
                        <label for="g-target">Target amount</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="g-target" name="target" type="text" inputmode="decimal" value="{{ $values['target'] }}" placeholder="0.00" autocomplete="off" @error('target') aria-invalid="true" aria-describedby="g-target-error" @enderror></div>
                        @error('target')<p class="error" id="g-target-error">{{ $message }}</p>@enderror
                    </div>
                    <x-anvil-ui::field name="target_date" label="Target date" type="date" :optional="true" :value="$values['target_date']" />
                </div>

                <fieldset class="choice-list">
                    <legend>Where its money is</legend>
                    <label class="choice"><input type="radio" name="money" value="{{ Goal::EARMARK }}" @checked($values['money'] === Goal::EARMARK)><span>Set aside inside an account<span class="help">An earmark: "$1,500 of Joint Savings is for the trip". Several goals can share one account.</span></span></label>
                    <label class="choice"><input type="radio" name="money" value="{{ Goal::WHOLE }}" @checked($values['money'] === Goal::WHOLE)><span>A whole account<span class="help">The goal's saved amount is the account's balance. That account then holds no earmarks.</span></span></label>
                    <label class="choice"><input type="radio" name="money" value="{{ Goal::BY_HAND }}" @checked($values['money'] === Goal::BY_HAND)><span>No account: I'll record it by hand<span class="help">Keep can't check it against a balance, and says so on the goal.</span></span></label>
                </fieldset>

                <div class="field">
                    <label for="g-account">Account <span class="muted">(not for a goal recorded by hand)</span></label>
                    <select id="g-account" name="account" aria-describedby="g-account-help">
                        <option value="">None</option>
                        @include('partials.account-options', ['accounts' => $accounts, 'selected' => $values['account']])
                    </select>
                    <p class="help" id="g-account-help">{{ $values['account'] !== null && isset($accountHelp[(int) $values['account']]) ? $accountHelp[(int) $values['account']] : 'Cards and loans hold money you owe, so they are not offered.' }}</p>
                </div>

                <x-anvil-ui::field name="starts_on" label="Starts on" type="date" :value="$values['starts_on']" help="The day it's made, unless you change it." />

                <fieldset class="stack-sm">
                    <legend>The emergency fund</legend>
                    @if ($emergencyTaken !== null)
                        <p class="help">{{ $emergencyTaken }} is the emergency fund. One goal at most can be.</p>
                    @else
                        <label class="choice"><input type="checkbox" name="emergency" value="1" @checked($values['emergency'])><span>This is the emergency fund<span class="help">One goal at most. Its target can be a number of months of essential spending instead of an amount.</span></span></label>
                        <x-anvil-ui::field name="target_months" label="Target, in months of essentials" :optional="true" inputmode="numeric" :value="$values['target_months']" help="For the emergency fund, with no target amount. Yours to set; there is no default." />
                    @endif
                </fieldset>

                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $goal === null ? 'Add the goal' : 'Save changes' }}</button>
                    <a href="{{ $goal === null ? route('plan') : route('goals.show', $goal) }}">Cancel</a>
                </div>
            </form>
        </section>
    </div>
@endsection

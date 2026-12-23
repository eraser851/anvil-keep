@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@php
    $editing = $account !== null;
    $title = $editing ? 'Edit '.$account->name : 'Add an account';
@endphp

@section('title', $title)
@section('heading', $title)

@section('eyebrow')
    <x-crumbs :trail="$editing
        ? ['Spending' => route('spending'), 'Accounts' => route('accounts.index'), $account->name => route('accounts.show', $account), 'Edit' => null]
        : ['Spending' => route('spending'), 'Accounts' => route('accounts.index'), 'Add an account' => null]" />
@endsection

@section('content')
    @include('partials.status')

    <div class="page-grid">
        <section class="panel" aria-label="{{ $editing ? 'The account' : 'The new account' }}">
            <form class="stack-lg" method="post" action="{{ $editing ? route('accounts.update', $account) : route('accounts.store') }}" novalidate>
                @csrf
                @if ($editing)
                    @method('PUT')
                @endif

                <div class="form-grid">
                    <x-anvil-ui::field name="name" label="Name" :value="$values['name']" placeholder="Everyday Checking" autocomplete="off" maxlength="100" required />
                    <div class="field">
                        <label for="field-kind">Kind</label>
                        <select id="field-kind" name="kind" aria-describedby="field-kind-help{{ $errors->has('kind') ? ' field-kind-error' : '' }}" @error('kind') aria-invalid="true" @enderror>
                            {{-- Keep 0.5 (mockup YM31): the banking kinds, then the investment kinds. --}}
                            @foreach (['Banking' => App\Accounts\AccountKind::banking(), 'Investments' => App\Accounts\AccountKind::investment()] as $group => $inGroup)
                                <optgroup label="{{ $group }}">
                                    @foreach ($inGroup as $kind)
                                        <option value="{{ $kind->value }}" @selected($values['kind'] === $kind->value) @if ($kind->taxAdvantagedByDefault()) data-tax-default @endif>{{ $kind->label() }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <p class="help" id="field-kind-help">Credit cards and loans are money you owe. Brokerage, retirement and crypto accounts hold investments; an HSA is a retirement account.@if ($editing && $account->kind->value !== $values['kind']) Was {{ $account->kind->label() }}: its transactions stay.@endif</p>
                        @error('kind')
                            <p class="error" id="field-kind-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                {{-- Keep 0.5 (mockup YM31): investment accounts only; the server leaves it off for the others. --}}
                <div class="field">
                    <input type="hidden" name="tax_advantaged" value="0">
                    <label class="choice" for="field-tax-advantaged"><input id="field-tax-advantaged" name="tax_advantaged" type="checkbox" value="1" @checked($values['tax_advantaged']) aria-describedby="field-tax-advantaged-help" data-tax-tick><span>Tax-advantaged</span></label>
                    <p class="help" id="field-tax-advantaged-help">For an investment account. On by default for retirement accounts and HSAs. Its sales are left out of the gains summary and counted; whether and how they are taxed depends on your own situation. Its value counts fully in net worth.</p>
                </div>

                <fieldset class="stack">
                    <legend>Opening balance</legend>
                    <p class="help">What was in the account, or what you owed on it, at the end of a day you choose. Keep adds the transactions after that day.</p>
                    <div class="form-grid">
                        <x-anvil-ui::field name="opened_on" label="On" type="date" :value="$values['opened_on']" required />
                        <div class="field">
                            <label for="field-opening">Amount</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="field-opening" name="opening" type="text" value="{{ $values['opening'] }}" placeholder="0.00" inputmode="decimal" autocomplete="off" @error('opening') aria-invalid="true" aria-describedby="field-opening-error" @enderror></div>
                            @error('opening')
                                <p class="error" id="field-opening-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="choice-row">
                        <label class="choice"><input type="radio" name="opening_sign" value="have" @checked($values['opening_sign'] === 'have')><span>I had this much</span></label>
                        <label class="choice"><input type="radio" name="opening_sign" value="owe" @checked($values['opening_sign'] === 'owe')><span>I owed this much</span></label>
                    </div>
                </fieldset>

                <div class="form-grid">
                    <x-anvil-ui::field name="institution" label="Bank or card company" :optional="true" :value="$values['institution']" placeholder="Lakeshore Bank" autocomplete="off" maxlength="100" />
                    <x-anvil-ui::field name="last4" label="Last four digits" :optional="true" :value="$values['last4']" placeholder="1234" inputmode="numeric" maxlength="4" autocomplete="off"
                        help="Only the last four. Keep never asks for a full account number; it uses these to tell your accounts apart and to match a bank file." />
                </div>

                @if ($owners !== [])
                    {{-- Keep 0.7 (H6, mockup account-edit-whose): where the account is counted; not shown in a household of one. --}}
                    <div class="stack-sm">
                        <fieldset class="choice-list" aria-describedby="field-whose-help{{ $errors->has('whose') ? ' field-whose-error' : '' }}">
                            <legend>Whose account is it?</legend>
                            @foreach ($owners as $owner)
                                <label><input type="radio" name="whose" value="{{ $owner->key }}" @checked($values['whose'] === $owner->key)> <span>{{ $owner->label }}</span><span class="muted">Counted under {{ $owner->label }} and Everyone.</span></label>
                            @endforeach
                        </fieldset>
                        <p class="help" id="field-whose-help">Everyone in the household can still see it, whichever you choose. It changes only where its balance and its transactions are counted when someone chooses a person.</p>
                        @error('whose')
                            <p class="error" id="field-whose-error">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                <div class="form-actions">
                    <button type="submit" class="button primary">{{ $editing ? 'Save changes' : 'Add account' }}</button>
                    <a class="button secondary" href="{{ $editing ? route('accounts.show', $account) : route('accounts.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        <div class="stack-lg">
            @if (! $editing)
                <section class="panel" aria-labelledby="kinds-title">
                    <div class="panel-heading"><div><p class="eyebrow">Kinds</p><h2 id="kinds-title">Which kind?</h2></div></div>
                    <dl class="facts">
                        <dt>Checking, savings, cash</dt><dd>Money you have. They add up to Cash on Home.</dd>
                        <dt>Credit card</dt><dd>Money you owe. Purchases are money out; a payment from checking is a transfer.</dd>
                        <dt>Loan</dt><dd>Money you owe, such as a car loan or a mortgage.</dd>
                        <dt>Other</dt><dd>Anything else you want to see.</dd>
                        <dt>Brokerage, retirement</dt><dd>Investments, with their cash: holdings, lots and gains on Plan › Investments. An HSA or an IRA is a retirement account.</dd>
                        <dt>Crypto exchange, wallet</dt><dd>Coins, and an exchange's cash.</dd>
                    </dl>
                </section>
            @else
                <section class="panel" aria-labelledby="match-title">
                    <div class="panel-heading"><div><p class="eyebrow">Bank files</p><h2 id="match-title">Matching bank files</h2></div></div>
                    <dl class="facts">
                        <dt>OFX and QFX</dt>
                        <dd>
                            @forelse ($ofxIds as $ids)
                                Matched by the bank's ids: {{ $ids->institution_id === null ? '' : 'institution '.$ids->institution_id.', ' }}account ending {{ $ids->last_four ?? '(no number)' }}. Remembered on {{ Show::day($ids->remembered_at) }}.@if (! $loop->last)<br>@endif
                            @empty
                                None yet. An OFX or QFX file for this account is matched the first time you choose it.
                            @endforelse
                        </dd>
                        <dt>CSV columns</dt><dd>@include('partials.csv-columns', ['columns' => $csvColumns, 'savedAt' => $csvSavedAt])</dd>
                    </dl>
                    @if ($ofxIds->isNotEmpty())
                        <form class="form-actions" method="post" action="{{ route('accounts.forget-ids', $account) }}">
                            @csrf
                            <button type="submit" class="button secondary small">Forget these ids</button>
                        </form>
                    @endif
                </section>

                @if ($account->isArchived())
                    <section class="panel" aria-labelledby="restore-title">
                        <div class="panel-heading"><div><p class="eyebrow">Archived</p><h2 id="restore-title">Restore this account</h2></div></div>
                        <div class="stack">
                            <p>{{ $account->name }} was archived on {{ Show::day($account->archived_at) }}. Restoring it brings it back into your lists and totals.</p>
                            <form class="form-actions" method="post" action="{{ route('accounts.restore', $account) }}">
                                @csrf
                                <button type="submit" class="button secondary">Restore account</button>
                            </form>
                        </div>
                    </section>
                @elseif ($count === 0 && $activityCount === 0)
                    <section class="panel danger-zone" aria-labelledby="delete-title">
                        <div class="panel-heading"><div><p class="eyebrow">Delete</p><h2 id="delete-title">Delete this account</h2></div></div>
                        <div class="stack">
                            <p>{{ $account->name }} has no transactions, so it can be deleted. The change history keeps a record of it.</p>
                            <form class="form-actions" method="post" action="{{ route('accounts.destroy', $account) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="button danger">Delete account</button>
                            </form>
                        </div>
                    </section>
                @else
                    <section class="panel danger-zone" aria-labelledby="archive-title">
                        <div class="panel-heading"><div><p class="eyebrow">Archive</p><h2 id="archive-title">Archive this account</h2></div></div>
                        <form class="stack" method="post" action="{{ route('accounts.archive', $account) }}" novalidate>
                            @csrf
                            {{-- Keep 0.3 (mockup account-archive, WM25). --}}
                            <p>{{ $account->name }} holds {{ $count > 0 ? Show::count($count, 'transaction') : Show::count($activityCount, 'investment activity', 'investment activities') }}, so it can't be deleted. Archiving hides it from the account pickers and lists. Its history stays in every past month: the budget, the reports and net worth don't change. You can restore it at any time.</p>
                            @if ($archiveWarning !== null)
                                <p>Its balance today is <strong class="amount">{{ $balance->format() }}</strong>. An account is archived when it's settled:</p>
                                <ul class="inline-list">
                                    <li><strong>Wait until the balance is {{ App\Money\Money::zero()->format() }}</strong>: pay it off and import the last statement first, then archive it.</li>
                                    <li><strong>Or give the day it closed</strong>: nothing can be added after that day, and its balance counts in your totals up to it.</li>
                                </ul>
                                <x-anvil-ui::field name="closed_on" label="Closed on" type="date" :value="old('closed_on', '')" help="On or after its last transaction, and no later than today." />
                            @endif
                            <div class="form-actions"><button type="submit" class="button danger">Archive account</button></div>
                        </form>
                    </section>
                @endif
            @endif

            @if ($editing && $account->kind->isInvestment())
                @include('accounts.methods', ['account' => $account, 'methods' => $methods])
            @endif
        </div>
    </div>
    @if ($editing ? $account->kind->isInvestment() : false)
        @include('partials.advice-foot')
    @endif
@endsection

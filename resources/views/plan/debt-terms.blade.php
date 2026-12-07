@extends('anvil-ui::layouts.app')

{{--
    A debt's terms, typed once (Keep 0.4, plan section D, X10; mockup XM25): the rate a year
    and the due day, how interest is worked, an optional promotional rate and its last day,
    "this rate can change", and the minimum payment (fixed, a percentage with a floor, or a
    percentage plus interest with a floor). Keep uses what is typed; the lender confirms.
--}}

@use('App\Plan\Debt\InterestMethod')
@use('App\Plan\Debt\MinimumRule')

@section('title', $account->name.': terms')
@section('heading', 'Plan')
@section('eyebrow', 'Plan')

@php
    $f = function (string $name, string $id) use ($errors) {
        return $errors->has($name) ? ' aria-invalid="true"' : '';
    };
    $desc = function (string $id, ?string $help, string $name) use ($errors) {
        $ids = trim(($help ? $id.'-help ' : '').($errors->has($name) ? $id.'-error' : ''));
        return $ids === '' ? '' : ' aria-describedby="'.$ids.'"';
    };
    $symbol = trim(App\Money\Currency::current()->symbol);
@endphp

@section('content')
    @include('plan.tabs')

    <div class="stack-lg form-narrow">
        @include('partials.status')

        <p class="lead">{{ implode(' · ', array_filter([$account->name, $balance->format().' today', $account->institution])) }}</p>

        <section class="panel" aria-labelledby="t-title">
            <div class="panel-heading"><div><p class="eyebrow">Terms</p><h2 id="t-title">{{ $terms === null ? 'Add its terms' : 'Change its terms' }}</h2><p class="muted small">From the statement or the loan papers. Keep uses what you type.</p></div></div>
            <form method="post" action="{{ route('plan.debt.terms.store', $account) }}" class="stack" novalidate>
                @csrf
                @method('PUT')
                <input type="hidden" name="back" value="{{ $back }}">

                <div class="form-grid">
                    <div class="field">
                        <label for="t-apr">Rate a year (APR), %</label>
                        <input id="t-apr" name="apr" type="text" inputmode="decimal" autocomplete="off" value="{{ $values['apr'] }}"{!! $desc('t-apr', 'help', 'apr') !!}{!! $f('apr', 't-apr') !!}>
                        <p class="help" id="t-apr-help">Up to three decimals. Not needed for no interest.</p>
                        @error('apr')<p class="error" id="t-apr-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="t-due">Due day <span class="muted">(optional)</span></label>
                        <input id="t-due" name="due_day" type="text" inputmode="numeric" autocomplete="off" value="{{ $values['due_day'] }}"{!! $desc('t-due', 'help', 'due_day') !!}{!! $f('due_day', 't-due') !!}>
                        <p class="help" id="t-due-help">1 to 31; a short month uses its last day.</p>
                        @error('due_day')<p class="error" id="t-due-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                <fieldset class="choice-list" @error('method') aria-describedby="t-method-error" @enderror>
                    <legend>How interest is worked</legend>
                    <label class="choice"><input type="radio" name="method" value="{{ InterestMethod::Monthly->value }}" @checked($values['method'] === InterestMethod::Monthly->value)><span>Monthly<span class="help">Balance × rate ÷ 12.</span></span></label>
                    <label class="choice"><input type="radio" name="method" value="{{ InterestMethod::Daily->value }}" @checked($values['method'] === InterestMethod::Daily->value)><span>Daily<span class="help">Balance × rate ÷ 365 × the days in the month. Check this against your lender's terms.</span></span></label>
                    <label class="choice"><input type="radio" name="method" value="{{ InterestMethod::None->value }}" @checked($values['method'] === InterestMethod::None->value)><span>No interest<span class="help">A loan from family, a 0% plan with no end date.</span></span></label>
                    @error('method')<p class="error" id="t-method-error">{{ $message }}</p>@enderror
                </fieldset>

                <fieldset class="stack-sm">
                    <legend>A promotional rate <span class="muted">(optional)</span></legend>
                    <div class="form-grid">
                        <div class="field">
                            <label for="t-promo">Promotional rate, %</label>
                            <input id="t-promo" name="promo_apr" type="text" inputmode="decimal" autocomplete="off" value="{{ $values['promo_apr'] }}"{!! $desc('t-promo', null, 'promo_apr') !!}{!! $f('promo_apr', 't-promo') !!}>
                            @error('promo_apr')<p class="error" id="t-promo-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="t-until">Its last day</label>
                            <input id="t-until" name="promo_until" type="date" value="{{ $values['promo_until'] }}"{!! $desc('t-until', null, 'promo_until') !!}{!! $f('promo_until', 't-until') !!}>
                            @error('promo_until')<p class="error" id="t-until-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <p class="help">A month uses it when the month's last day is on or before its last day.</p>
                </fieldset>

                <label class="choice"><input type="checkbox" name="can_change" value="1" @checked($values['can_change'])><span>This rate can change<span class="help">The plan takes it as constant, and says so beside the debt.</span></span></label>

                <fieldset class="choice-list" @error('minimum') aria-describedby="t-minimum-error" @enderror>
                    <legend>Minimum payment</legend>
                    <label class="choice"><input type="radio" name="minimum" value="{{ MinimumRule::Fixed->value }}" @checked($values['minimum'] === MinimumRule::Fixed->value)><span>A fixed amount</span></label>
                    <label class="choice"><input type="radio" name="minimum" value="{{ MinimumRule::Percent->value }}" @checked($values['minimum'] === MinimumRule::Percent->value)><span>A percentage of the balance after that month's interest, with a floor</span></label>
                    <label class="choice"><input type="radio" name="minimum" value="{{ MinimumRule::PercentPlusInterest->value }}" @checked($values['minimum'] === MinimumRule::PercentPlusInterest->value)><span>A percentage plus that month's interest, with a floor</span></label>
                    @error('minimum')<p class="error" id="t-minimum-error">{{ $message }}</p>@enderror
                    <div class="form-grid">
                        <div class="field">
                            <label for="t-amount">Fixed amount</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ $symbol }}</span><input id="t-amount" name="amount" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" value="{{ $values['amount'] }}"{!! $desc('t-amount', null, 'amount') !!}{!! $f('amount', 't-amount') !!}></div>
                            @error('amount')<p class="error" id="t-amount-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="t-pc">Percentage</label>
                            <input id="t-pc" name="percent" type="text" inputmode="decimal" autocomplete="off" value="{{ $values['percent'] }}"{!! $desc('t-pc', null, 'percent') !!}{!! $f('percent', 't-pc') !!}>
                            @error('percent')<p class="error" id="t-pc-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="t-floor">At least</label>
                            <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ $symbol }}</span><input id="t-floor" name="floor" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" value="{{ $values['floor'] }}"{!! $desc('t-floor', null, 'floor') !!}{!! $f('floor', 't-floor') !!}></div>
                            @error('floor')<p class="error" id="t-floor-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <p class="help">The fixed amount for a fixed minimum; the percentage and the floor for the other two. Percentages to three decimals; the result is half up to the cent, never more than what is owed. How your issuer really works it out is for them to confirm; Keep uses what you type.</p>
                </fieldset>

                <div class="form-actions">
                    <button type="submit" class="button primary">Save the terms</button>
                    <a href="{{ $back === 'account' ? route('accounts.show', $account) : route('plan.debt') }}">Cancel</a>
                </div>
            </form>
        </section>
    </div>
@endsection

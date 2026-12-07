@extends('anvil-ui::layouts.app')

{{--
    "Update to the statement's balance" (Keep 0.4, X13; mockup XM33), on a loan's or a
    card's page: type the lender's balance and its date, see the one transaction Keep
    would add, then add it. Keep never adds it by itself.
      preview   [keep, lender, difference, date] in cents after "Work out the difference", or null
      category  the Interest and fees category, or null (it is added with the transaction)
--}}

@use('App\Money\Money')
@use('App\Support\Show')

@section('title', $account->name.': the statement\'s balance')
@section('heading', $account->name)

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Accounts' => route('accounts.index'), $account->name => route('accounts.show', $account), 'The statement\'s balance' => null]" />
@endsection

@php
    $p = $preview === null ? null : ['keep' => Money::ofMinor($preview['keep']), 'lender' => Money::ofMinor($preview['lender']), 'difference' => Money::ofMinor($preview['difference']), 'date' => $preview['date']];
    $symbol = trim(App\Money\Currency::current()->symbol);
@endphp

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')

        <p class="lead">{{ implode(' · ', array_filter([$account->name, $account->institution, $keepToday->negated()->format().' owed in Keep on '.Show::shortDay($today)])) }}</p>

        <section class="panel stack" aria-labelledby="sb">
            <div class="panel-heading"><div><p class="eyebrow">When the interest isn't in the bank's files</p><h2 id="sb">Update to the statement's balance</h2></div></div>
            <p>When the bank's files carry the payments but not the interest, Keep's balance falls by the whole payment. Type the balance on the lender's statement and Keep adds <strong>one</strong> transaction for the difference. Keep never adds it by itself.</p>
            <form method="post" action="{{ route('accounts.statement.store', $account) }}" class="stack" novalidate>
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="sb-bal">The statement's balance (owed)</label>
                        <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ $symbol }}</span><input id="sb-bal" name="balance" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" value="{{ old('balance') }}" @error('balance') aria-invalid="true" aria-describedby="sb-bal-error" @enderror></div>
                        @error('balance')<p class="error" id="sb-bal-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="sb-date">On</label>
                        <input id="sb-date" name="date" type="date" max="{{ $today }}" value="{{ old('date', $today) }}" @error('date') aria-invalid="true" aria-describedby="sb-date-error" @enderror>
                        @error('date')<p class="error" id="sb-date-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                @if ($p !== null && ! $p['difference']->isZero())
                    <input type="hidden" name="checked" value="{{ $p['difference']->minor() }}">
                    <div class="notice info" role="status">
                        <strong>Keep will add:</strong> {{ Show::shortDay($p['date']) }} · Update to the statement's balance · Bills › Interest and fees · {{ $p['difference']->formatSigned() }}. Keep has {{ $p['keep']->negated()->format() }} owed at the end of {{ Show::monthDay($p['date']) }}; the statement says {{ $p['lender']->negated()->format() }}. In the history as typed by you{{ $who !== null ? ', '.$who : '' }}.
                        @if ($category === null) Interest and fees is added to Bills with it: it is a new category in 0.4.@endif
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="button primary" name="step" value="add">Add it</button>
                        <button type="submit" class="button secondary" name="step" value="check">Work it out again</button>
                        <a href="{{ route('accounts.show', $account) }}">Cancel</a>
                    </div>
                @else
                    @if ($p !== null)
                        <div class="notice info" role="status"><strong>Nothing to add:</strong> Keep's balance at the end of {{ Show::monthDay($p['date']) }} is already the statement's, {{ $p['lender']->negated()->format() }} owed.</div>
                    @endif
                    <div class="form-actions">
                        <button type="submit" class="button primary" name="step" value="check">Work out the difference</button>
                        <a href="{{ route('accounts.show', $account) }}">Cancel</a>
                    </div>
                @endif
            </form>
        </section>
        <p class="muted small">Interest and fees is a category in Bills{{ $category === null ? ', added with the first transaction it is used for' : '' }}. The transaction is an ordinary one: change or delete it like any other.</p>
    </div>
@endsection

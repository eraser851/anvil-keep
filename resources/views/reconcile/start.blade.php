{{--
    Reconcile, step 1 (Keep 0.3, W6; mockup recon-start): the statement's end date and
    closing balance. A card's or a loan's balance is typed as the statement prints it
    (WM1). The last import's balance is offered as a link that fills the form, never
    filled in by itself (WM2).
--}}
@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Reconcile\ReconciliationService')

@section('title', 'Reconcile')
@section('heading', 'Reconcile')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Accounts' => route('accounts.index'), $account->name => route('accounts.show', $account), 'Reconcile' => null]" />
@endsection

@section('content')
    <div class="stack-lg form-narrow">
        @include('partials.status')

        <section class="panel" aria-labelledby="start-title">
            <div class="panel-heading"><div><p class="eyebrow">Reconcile</p><h2 id="start-title">Start with the statement</h2></div></div>
            <form class="stack" method="post" action="{{ route('reconcile.store') }}" novalidate>
                @csrf
                <div class="field">
                    <label for="r-account">Account</label>
                    <select id="r-account" name="account" aria-describedby="r-account-help{{ $errors->has('account') ? ' r-account-error' : '' }}" @error('account') aria-invalid="true" @enderror>
                        @include('partials.account-options', ['accounts' => $accounts, 'selected' => old('account', $account->id)])
                    </select>
                    <p class="help" id="r-account-help">
                        @if ($last !== null)
                            {{ $account->name }} was last reconciled to {{ Show::day($last->statement_date) }}, at {{ $last->closingBalance()->format() }}.
                        @else
                            {{ $account->name }} hasn't been reconciled yet: the first statement starts from its opening balance, {{ $account->openingBalance()->format() }} on {{ Show::day($account->opening_date) }}.
                        @endif
                    </p>
                    @error('account')
                        <p class="error" id="r-account-error">{{ $message }}</p>
                    @enderror
                </div>

                <x-anvil-ui::field name="date" label="The statement's end date" type="date" :value="$values['date']" help="The “closing date” or “statement period ends” on the statement." required />

                <div class="field">
                    <label for="r-balance">Its closing balance</label>
                    <div class="money-input"><span class="money-prefix" aria-hidden="true">{{ trim(App\Money\Currency::current()->symbol) }}</span><input id="r-balance" name="balance" type="text" value="{{ $values['balance'] }}" inputmode="decimal" autocomplete="off" aria-describedby="r-balance-help{{ $errors->has('balance') ? ' r-balance-error' : '' }}" @error('balance') aria-invalid="true" @enderror></div>
                    <p class="help" id="r-balance-help">
                        @if ($owed)
                            For a {{ $account->kind->value === 'loan' ? 'loan' : 'card' }}, type the balance as the statement prints it: what you owe, as a plus amount. Keep shows money you owe as a minus amount, so it turns it round. A balance in your favour is typed with a minus sign.
                        @else
                            As the statement prints it. A minus sign for an overdrawn account.
                        @endif
                    </p>
                    @error('balance')
                        <p class="error" id="r-balance-error">{{ $message }}</p>
                    @enderror
                </div>

                @if ($offer !== null)
                    @php $printed = ReconciliationService::asStatement($account, $offer['balance']); @endphp
                    <div class="notice info" role="note">
                        <strong>A balance from your last import</strong>
                        The file {{ $offer['file'] }}, imported {{ Show::shortDay($offer['imported_at']) }}, says {{ $account->name }} stood at <span class="amount">{{ $offer['balance']->format() }}</span> on {{ Show::day($offer['date']) }}. That is not a statement, but it can be reconciled to as one.
                        <a href="{{ route('reconcile.create', ['account' => $account->id, 'date' => $offer['date'], 'balance' => $printed->toPlainString()]) }}">Use {{ $offer['balance']->format() }} on {{ Show::monthDay($offer['date']) }}</a>
                    </div>
                @endif

                <div class="form-actions">
                    <button type="submit" class="button primary">Start</button>
                    <a href="{{ route('accounts.show', $account) }}">Cancel</a>
                </div>
            </form>
        </section>

        <p class="muted small">Reconciling checks Keep against a statement, to the cent. You tick what the statement lists; Keep never adds an entry to make it match.</p>
    </div>
@endsection

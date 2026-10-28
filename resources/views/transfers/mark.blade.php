@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Models\Transaction')

@section('title', 'Mark as a transfer')
@section('heading', 'Mark as a transfer')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), $transaction->account->name => route('accounts.show', $transaction->account), 'Mark as a transfer' => null]" />
@endsection

@section('content')
    @php
        $out = $transaction->amount()->isNegative();
        $other = $transaction->amount()->negated();
    @endphp
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel stack" aria-labelledby="this-title">
            <h2 id="this-title">This transaction</h2>
            <dl class="facts">
                <dt>Date</dt><dd>{{ Show::day($transaction->date) }}</dd>
                <dt>Account</dt><dd>{{ $transaction->account->name }}</dd>
                <dt>Payee</dt><dd>{{ $transaction->payee }}</dd>
                <dt>Amount</dt><dd><span class="amount">{{ $transaction->amount()->formatSigned() }}</span></dd>
            </dl>
        </section>

        <section class="panel" aria-labelledby="where-title">
            <div class="stack-lg">
                <h2 id="where-title">{{ $out ? 'Where did the money go?' : 'Where did the money come from?' }}</h2>

                <form class="filters" method="get" action="{{ route('transactions.transfer', $transaction) }}" novalidate>
                    <div class="field wide">
                        <label for="mk-account">{{ $out ? 'To which of your accounts' : 'From which of your accounts' }}</label>
                        <select id="mk-account" name="to">
                            <option value="" @selected($to === null)>Choose an account</option>
                            @include('partials.account-options', ['accounts' => $accounts, 'selected' => $to?->id])
                        </select>
                    </div>
                    <div class="filter-actions"><button type="submit" class="button secondary">Look for the other side</button></div>
                </form>

                @if ($to !== null)
                    <form class="stack-lg" method="post" action="{{ route('transactions.transfer.store', $transaction) }}" novalidate>
                        @csrf
                        <input type="hidden" name="to" value="{{ $to->id }}">
                        <fieldset class="stack-sm" @error('other') aria-describedby="mk-other-error" @enderror>
                            <legend>The other side</legend>
                            <p class="help">Keep looked in {{ $to->name }} for the same amount, the other way, within {{ Show::count($days, 'day') }}.@if ($candidates->isEmpty()) It found none.@endif</p>
                            <div class="choice-stack">
                                @foreach ($candidates as $candidate)
                                    @php $gap = (int) abs($candidate->date->diffInDays($transaction->date)); @endphp
                                    <label class="choice">
                                        <input type="radio" name="other" value="link:{{ $candidate->id }}" @checked($loop->first)>
                                        <span>Link it with {{ $candidate->amount()->formatSigned() }} on {{ Show::shortDay($candidate->date) }}, “{{ $candidate->payee }}”
                                            <span class="help">{{ $candidate->source === Transaction::IMPORTED ? 'Imported' : 'Added' }} {{ Show::relativeDay($candidate->created_at) }}.@if ($loop->first) The closest match: same amount, {{ $gap === 0 ? 'the same day' : Show::count($gap, 'day').' '.($candidate->date->greaterThan($transaction->date) ? 'later' : 'earlier') }}.@endif</span>
                                        </span>
                                    </label>
                                @endforeach
                                <label class="choice">
                                    <input type="radio" name="other" value="add" @checked($candidates->isEmpty())>
                                    <span>Add the other side: {{ $other->formatSigned() }} on {{ Show::shortDay($transaction->date) }} in {{ $to->name }}
                                        <span class="help">For when that account's statement isn't in Keep.</span>
                                    </span>
                                </label>
                            </div>
                            @error('other')
                                <p class="error" id="mk-other-error">{{ $message }}</p>
                            @enderror
                        </fieldset>
                        <p class="muted">Both stay as they came from the bank. Linked, they move money between the two balances and aren't counted as money in or out. You can unlink them later.</p>
                        <div class="form-actions">
                            <button type="submit" class="button primary">Mark as a transfer</button>
                            <a class="button secondary" href="{{ route('transactions.edit', $transaction) }}">Cancel</a>
                        </div>
                    </form>
                @else
                    <div class="form-actions"><a class="button secondary" href="{{ route('transactions.edit', $transaction) }}">Cancel</a></div>
                @endif
            </div>
        </section>
    </div>
@endsection

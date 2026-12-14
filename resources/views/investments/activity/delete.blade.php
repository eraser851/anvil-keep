@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Removing an investment activity (Keep 0.5, step 8): what goes with it (its cash, a
    transfer's other half, the lots it made), a refusal said before the button when what is
    left would no longer add up, and a question first when its cash is on a finished
    reconciliation.
      row, peer    InvestmentActivityController::listRows() rows
      reconciled   ActivityPreview::reconciledOnRemove()
      refusal      the service's refusal, or null
--}}

@section('title', 'Remove this activity?')
@section('heading', 'Remove this activity?')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), $row['label'] => route('plan.investments.activity.edit', $row['edit_id']), 'Remove' => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg narrow">
        @include('partials.status')

        <section class="panel stack" aria-label="The activity to remove">
            <dl class="facts">
                <dt>Kind</dt><dd>{{ $row['label'] }}</dd>
                <dt>Date</dt><dd>{{ Show::day($row['date']) }}</dd>
                <dt>Account</dt><dd>{{ $row['account'] }}</dd>
                @if ($row['symbol'] !== null)
                    <dt>Security</dt><dd><span class="sym">{{ $row['symbol'] }}</span>@if ($row['quantity'] !== null), {{ Show::quantity($row['quantity']) }}@endif</dd>
                @endif
                <dt>Cash</dt><dd>@forelse ($row['cash'] as $amount)<span class="amount">{{ $amount->formatSigned() }}</span>{{ $loop->last ? '' : ', ' }}@empty No cash @endforelse</dd>
                <dt>Lots</dt><dd>{{ $row['lots'] }}</dd>
            </dl>

            @if ($peer !== null)
                <div class="notice warning" role="note"><strong>It is a transfer between your accounts</strong>Its other half, {{ mb_strtolower($peer['label']) }} in {{ $peer['account'] }}, is removed with it.</div>
            @endif

            <p>Its cash rows go with it, and the lots are worked out again from the activity left.</p>

            @if ($refusal !== null)
                <div class="notice danger" role="alert"><strong>It can't be removed as things are</strong>{{ $refusal }}</div>
            @endif

            @if ($reconciled !== [])
                <div class="notice warning" role="alert">
                    <strong>Its cash is reconciled.</strong>
                    @foreach ($reconciled as $r)
                        {{ $r['payee'] }}, {{ $r['amount'] }} on {{ $r['date'] }} in {{ $r['account'] }}, is on the statement of {{ $r['statement'] }}, which matched to the cent.
                    @endforeach
                    Removing it makes that statement no longer add up; Keep will mark it <q>Changed since</q> so you can check it.
                </div>
            @endif

            <p class="muted">The change history keeps a record that it was removed, and what it said.</p>

            <form class="form-actions" method="post" action="{{ route('plan.investments.activity.destroy', $activity->id) }}" novalidate>
                @csrf
                @method('DELETE')
                @if ($reconciled !== [])
                    <input type="hidden" name="reconciled_ok" value="1">
                @endif
                @if ($refusal === null)
                    <button type="submit" class="button danger">{{ $reconciled !== [] ? 'Remove it anyway' : 'Remove activity' }}</button>
                @endif
                <a class="button secondary" href="{{ route('plan.investments.activity.edit', $row['edit_id']) }}">{{ $reconciled !== [] ? 'Keep it as reconciled' : 'Keep it' }}</a>
            </form>
        </section>
    </div>
    @include('partials.advice-foot')
@endsection

@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Undoing an activity file as a whole (Keep 0.5, plan section G, the follow-up to step 10):
    the activities that go (both halves of each transfer, with their cash), those changed since
    the import (they go too), a refusal said before the button when what would be left no
    longer adds up, and a question first when any of their cash is on a finished reconciliation.
      file     the Import; account  the account it was imported into; by  who imported it
      summary  ActivityImports::undoPreview(); rows  InvestmentActivityController::listRows()
--}}

@section('title', 'Undo this activity file?')
@section('heading', 'Undo this activity file?')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), 'Imports' => route('plan.investments.activity.imports'), 'Undo' => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        <section class="panel stack" aria-label="The file">
            <dl class="facts">
                <dt>File</dt><dd>{{ $file->file_name }}</dd>
                <dt>Into</dt><dd>{{ $account?->name ?? 'An account that was deleted' }}</dd>
                <dt>Imported</dt><dd>{{ Show::moment($file->imported_at) }}@if ($by !== null), by {{ $by }}@endif</dd>
                <dt>To remove</dt><dd>{{ Show::count(count($summary['ids']), 'activity', 'activities') }}@if ($summary['accounts'] !== []), in {{ Show::list($summary['accounts']) }}@endif; {{ Show::count($summary['cash'], 'cash row') }}</dd>
            </dl>

            <p>Undoing removes {{ count($summary['ids']) === 1 ? 'it' : 'all '.count($summary['ids']).', together' }}, with {{ count($summary['ids']) === 1 ? 'its' : 'their' }} cash and both halves of each transfer the file added, and the lots are worked out again from the activity left. Activity you typed yourself stays.</p>

            @if ($summary['removed_since'] > 0)
                <p class="muted">{{ Show::count($summary['removed_since'], 'activity', 'activities') }} it added {{ $summary['removed_since'] === 1 ? 'was' : 'were' }} removed since, so {{ $summary['removed_since'] === 1 ? 'it is' : 'they are' }} already gone.</p>
            @endif

            @if ($summary['changed'] !== [])
                <div class="notice warning" role="note"><strong>{{ count($summary['changed']) === 1 ? 'One of them was changed since the import' : count($summary['changed']).' of them were changed since the import' }}</strong>
                    {{ count($summary['changed']) === 1 ? 'It is still the file\'s, so it goes too, with the change' : 'They are still the file\'s, so they go too, with the changes' }}:
                    <ul>
                        @foreach ($summary['changed'] as $line)
                            <li>{{ ucfirst($line) }}.</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($summary['refusal'] !== null)
                <div class="notice danger" role="alert"><strong>It can't be undone as things are</strong>{{ $summary['refusal'] }}</div>
            @endif

            @if ($summary['reconciled'] !== [] && $summary['refusal'] === null)
                <div class="notice warning" role="alert">
                    <strong>Some of its cash is reconciled.</strong>
                    @foreach ($summary['reconciled'] as $r)
                        {{ $r['payee'] }}, {{ $r['amount'] }} on {{ $r['date'] }} in {{ $r['account'] }}, is on the statement of {{ $r['statement'] }}, which matched to the cent.
                    @endforeach
                    Undoing the file makes {{ count($summary['reconciled']) === 1 ? 'that statement' : 'those statements' }} no longer add up; Keep will mark {{ count($summary['reconciled']) === 1 ? 'it' : 'them' }} <q>Changed since</q> so you can check.
                </div>
            @endif

            @if ($rows !== [])
                <div class="table-wrap" role="region" aria-labelledby="iu-cap" tabindex="0">
                    <table class="act-table two-line">
                        <caption id="iu-cap">What goes</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Kind</th><th scope="col">Account</th><th scope="col">Security</th><th scope="col" class="num">Quantity</th><th scope="col" class="num">Cash</th><th scope="col">What it does to the lots</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td data-label="Date">{{ Show::shortDay($row['date']) }}</td>
                                    <td data-label="Kind">{{ $row['label'] }}</td>
                                    <td data-label="Account">{{ $row['account'] }}</td>
                                    <td data-label="Security">@if ($row['symbol'] !== null)<span class="sym">{{ $row['symbol'] }}</span>@else — @endif</td>
                                    <td data-label="Quantity" class="num">{{ $row['quantity'] === null ? '—' : Show::quantity($row['quantity']) }}</td>
                                    <td data-label="Cash" class="num">@forelse ($row['cash'] as $amount)<span class="amount">{{ $amount->formatSigned() }}</span>{{ $loop->last ? '' : ', ' }}@empty No cash @endforelse</td>
                                    <td data-label="Lots">{{ $row['lots'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <p class="muted">The change history keeps a record of the import, of each activity removed and of the undo, together.</p>

            <form class="form-actions" method="post" action="{{ route('plan.investments.activity.imports.undo.store', $file->id) }}" novalidate>
                @csrf
                @if ($summary['reconciled'] !== [])
                    <input type="hidden" name="reconciled_ok" value="1">
                @endif
                @if ($summary['refusal'] === null)
                    <button type="submit" class="button danger">{{ $summary['reconciled'] !== [] ? 'Undo it anyway' : 'Undo this file' }}</button>
                @endif
                <a class="button secondary" href="{{ route('plan.investments.activity.imports', ['account' => $file->account_id]) }}">{{ $summary['reconciled'] !== [] ? 'Keep it as reconciled' : 'Keep the file' }}</a>
            </form>
        </section>
    </div>
    @include('partials.advice-foot')
@endsection

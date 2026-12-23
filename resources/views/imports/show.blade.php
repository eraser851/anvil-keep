@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Imports\StatementWords')

@section('title', $import->file_name)
@section('heading', $import->isUndone() ? 'Import undone' : (session('imported') ? 'Import finished' : 'An import'))

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), $import->file_name => null]" />
@endsection

@section('content')
    @php
        $one = $accounts->count() === 1 ? $accounts->first() : null;
        $dates = $added->map(fn ($r) => $r->date?->format('Y-m-d'))->filter();
        $notReadLines = $unreadable->pluck('line')->all();
    @endphp

    @if (session('imported'))
        @include('imports.steps', ['at' => 4, 'second' => $import->format === 'csv' ? 'Match the columns' : 'Match the accounts'])
    @endif

    <div class="stack-lg">
        @include('partials.status')

        @if ($import->isUndone())
            <div class="notice warning" role="status"><strong>This import was undone on {{ Show::moment($import->undone_at) }}@if ($undoneBy !== null) by {{ $undoneBy }}@endif.</strong>{{ Show::count($import->removed_count, 'transaction') }} it had added {{ $import->removed_count === 1 ? 'was' : 'were' }} removed. The record of what the file held stays here.</div>
        @else
            <div class="notice success" role="status"><strong>Imported {{ Show::count($import->added_count, 'transaction') }} into {{ $names }}{{ $import->skipped_count > 0 ? '; '.Show::count($import->skipped_count, 'possible duplicate').' skipped' : '' }}.</strong>{{ $import->unreadable_count > 0 ? Show::count($import->unreadable_count, 'row').' couldn\'t be read and '.($import->unreadable_count === 1 ? 'was' : 'were').' not imported. ' : '' }}{{ $import->skipped_count + $import->unreadable_count + $import->already_count + $import->before_opening_count > 0 ? 'Everything is listed below.' : '' }}@if ($undo !== null) <x-change-link href="{{ route('imports.undo', $import) }}">Undo this import</x-change-link>@endif</div>
        @endif

        <section class="stat-strip" aria-label="What the import did">
            <div><p>Added</p><strong>{{ $import->added_count }}</strong><small class="stat-note">@if ($dates->isNotEmpty()){{ Show::shortDay($dates->min()) }} to {{ Show::shortDay($dates->max()) }}@else Nothing new @endif</small></div>
            <div><p>Skipped</p><strong>{{ $import->skipped_count + $import->already_count }}</strong><small class="stat-note">{{ $import->already_count > 0 ? Show::count($import->already_count, 'already in Keep', 'already in Keep') : 'Possible duplicates' }}</small></div>
            <div><p>Not read</p><strong>{{ $import->unreadable_count }}</strong><small class="stat-note">@if ($notReadLines === []) None @else Row{{ count($notReadLines) === 1 ? '' : 's' }} {{ implode(count($notReadLines) === 2 ? ' and ' : ', ', $notReadLines) }}@endif</small></div>
            @if ($one !== null)
                <div><p>{{ $one->name }}</p><strong class="amount">{{ $balances[$one->id]->format() }}</strong><small class="stat-note">Balance now</small></div>
            @else
                <div><p>Accounts</p><strong>{{ $accounts->count() }}</strong><small class="stat-note">{{ $names }}</small></div>
            @endif
        </section>

        @if (! $import->isUndone() && $stillThere > 0)
            <section class="panel" aria-labelledby="next-title">
                <div class="panel-heading"><div><p class="eyebrow">{{ Gate::allows('change-household') ? 'Next' : 'Now' }}</p><h2 id="next-title">{{ Gate::allows('change-household') ? 'Give them categories' : 'They have no category yet' }}</h2></div></div>
                <div class="stack">
                    @can('change-household')
                        <p>The new transactions have no category yet. Tick several at once in Spending to give them one category together.</p>
                    @endcan
                    <div class="form-actions">
                        <a class="button primary" href="{{ route('spending', array_filter(['category' => 'none', 'month' => 'all', 'account' => $one?->id])) }}">{{ Gate::allows('change-household') ? 'Give them categories' : 'See them in Spending' }}</a>
                        @foreach ($accounts as $account)
                            <a class="button secondary" href="{{ route('accounts.show', $account) }}">See {{ $account->name }}</a>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        @if ($skipped->isNotEmpty() || $kept->isNotEmpty() || $unreadable->isNotEmpty() || $beforeOpening->isNotEmpty() || $alreadyRows->isNotEmpty() || $matched->isNotEmpty())
        <div class="grid-2">
            @if ($skipped->isNotEmpty() || $kept->isNotEmpty())
                <section class="panel" aria-labelledby="skipped-title">
                    <div class="panel-heading"><div><p class="eyebrow">Skipped</p><h2 id="skipped-title">Possible duplicates ({{ $skipped->count() + $kept->count() }})</h2></div></div>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">Rows found as possible duplicates</caption>
                            <thead><tr><th scope="col">Row</th><th scope="col" class="numeric">Amount</th><th scope="col"><span class="visually-hidden">Import it anyway</span></th></tr></thead>
                            <tbody>
                                @foreach ($skipped->concat($kept)->sortBy('line') as $row)
                                    <tr>
                                        <td><span class="payee">{{ $row->bank_text }}</span><span class="meta">{{ Show::shortDay($row->date) }} · row {{ $row->line }}</span></td>
                                        <td class="numeric" data-label="Amount"><span class="amount">{{ $row->amount()?->formatSigned() }}</span></td>
                                        <td class="actions-cell">
                                            <div class="row-actions">
                                                @if ($row->status === App\Imports\RowStatus::DUPLICATE_KEPT)
                                                    <span class="status success chip ok">Kept</span>
                                                @elseif (! $import->isUndone())
                                                    @can('change-household')
                                                    <form method="post" action="{{ route('imports.rows.keep', [$import, $row]) }}">
                                                        @csrf
                                                        <button type="submit" class="button secondary small">Import anyway<span class="visually-hidden">: {{ $row->bank_text }}, row {{ $row->line }}</span></button>
                                                    </form>
                                                    @endcan
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            @if ($unreadable->isNotEmpty())
                <section class="panel" aria-labelledby="notread-title">
                    <div class="panel-heading"><div><p class="eyebrow">Not read</p><h2 id="notread-title">Rows that couldn't be read ({{ $unreadable->count() }})</h2></div></div>
                    <ul class="stack-sm">
                        @foreach ($unreadable as $row)
                            <li><strong>Row {{ $row->line }}:</strong> {{ $row->reason }} <span class="meta">{{ StatementWords::row($row) }}</span></li>
                        @endforeach
                    </ul>
                    <div class="form-actions"><x-change-link class="button secondary small" href="{{ route('transactions.create', array_filter(['account' => $one?->id])) }}">Add one by hand</x-change-link></div>
                </section>
            @endif

            @if ($beforeOpening->isNotEmpty() || $alreadyRows->isNotEmpty())
                <section class="panel" aria-labelledby="had-title">
                    <div class="panel-heading"><div><p class="eyebrow">Not imported</p><h2 id="had-title">Rows Keep already had</h2></div></div>
                    <div class="stack">
                        <ul class="stack-sm">
                            @if ($alreadyRows->isNotEmpty())
                                <li>{{ Show::count($alreadyRows->count(), 'row') }} had a bank id, a date and an amount that were already in Keep: the same {{ $alreadyRows->count() === 1 ? 'transaction' : 'transactions' }}.</li>
                            @endif
                            @if ($beforeOpening->isNotEmpty())
                                <li>{{ Show::count($beforeOpening->count(), 'row') }} {{ $beforeOpening->count() === 1 ? 'was' : 'were' }} on or before the opening date, so the opening balance already held {{ $beforeOpening->count() === 1 ? 'it' : 'them' }}.</li>
                            @endif
                        </ul>
                        @if ($alreadyRows->isNotEmpty() && ! $import->isUndone())
                            <details class="disclosure">
                                <summary>The {{ Show::count($alreadyRows->count(), 'row') }} already in Keep</summary>
                                <div class="table-wrap">
                                    <table class="stack-table">
                                        <caption class="visually-hidden">Rows whose bank id, date and amount were already in Keep</caption>
                                        <thead><tr><th scope="col">Row</th><th scope="col" class="numeric">Amount</th><th scope="col"><span class="visually-hidden">Import it anyway</span></th></tr></thead>
                                        <tbody>
                                            @foreach ($alreadyRows as $row)
                                                <tr>
                                                    <td><span class="payee">{{ $row->bank_text }}</span><span class="meta">{{ Show::shortDay($row->date) }} · row {{ $row->line }}</span></td>
                                                    <td class="numeric" data-label="Amount"><span class="amount">{{ $row->amount()?->formatSigned() }}</span></td>
                                                    <td class="actions-cell">
                                                        <div class="row-actions">
                                                            @can('change-household')
                                                            <form method="post" action="{{ route('imports.rows.keep', [$import, $row]) }}">
                                                                @csrf
                                                                <button type="submit" class="button secondary small">Import anyway<span class="visually-hidden">: {{ $row->bank_text }}, row {{ $row->line }}</span></button>
                                                            </form>
                                                            @endcan
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        @endif
                    </div>
                </section>
            @endif

            @if ($matched->isNotEmpty())
                <section class="panel" aria-labelledby="matched-title">
                    <div class="panel-heading"><div><p class="eyebrow">Matched</p><h2 id="matched-title">Ones you typed ({{ $matched->count() }})</h2></div></div>
                    <ul class="stack-sm">
                        @foreach ($matched as $row)
                            <li>Row {{ $row->line }}, <span class="payee">{{ $row->bank_text }}</span>, {{ $row->amount()?->formatSigned() }}: @if ($row->transaction_id !== null)<a href="{{ route('transactions.edit', $row->transaction_id) }}">the one you typed</a>@else the one you typed, since deleted,@endif took the bank's text and id, and kept your payee, category and memo.</li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
        @endif

        @if ($undo !== null)
            @can('change-household')
            <section class="panel danger-zone" aria-labelledby="undo-title">
                <div class="panel-heading"><div><p class="eyebrow">Undo</p><h2 id="undo-title">Undo this import</h2></div></div>
                <div class="stack">
                    <p>Removes the {{ Show::count($undo->transactionCount, 'transaction') }} this import added, all together{{ collect($undo->balances)->map(fn ($b, $i) => ($i === 0 ? ', and puts ' : ($i === count($undo->balances) - 1 ? ' and ' : ', ')).$b['account']->name.'\'s balance back to '.$b['after']->format())->implode('') }}. You can also do it later, from Imports.</p>
                    <div class="form-actions"><x-change-link class="button danger" href="{{ route('imports.undo', $import) }}">Undo this import</x-change-link></div>
                </div>
            </section>
            @endcan
        @endif
    </div>
@endsection

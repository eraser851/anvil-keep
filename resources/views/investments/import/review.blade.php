@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Invest\ActivityKind')
@use('App\Invest\ActivityFiles\ActivityFile')

{{--
    Importing activity, step 3, the review (Keep 0.5, plan section G and step 10, mockups YM28
    and YM29): every row of the file with how Keep reads it or why it is left out (a duplicate,
    already in Keep, an unknown action, an unknown symbol, unreadable, refused until a value is
    typed), a sign read by its action, and whether the file as a whole would be refused (a sale
    of more than is held...). Nothing is added before the button.
      pending, account, mapping  the file; file  ActivityFile; counts  rows in each state
      refusal  {line, message} when adding the rows would be refused, else null; range  first and last day
      other  the account transfers go to and come from, or null; remembered  read with the account's remembered columns
--}}

@section('title', 'Import activity')
@section('heading', 'Import activity')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), 'Import, step 3 of 3' => null]" />
@endsection

@section('content')
    @include('investments.tabs')

    @php
        $hasId = $mapping->column('id') !== null;
        $moneyLabel = $mapping->column('amount') !== null ? 'Amount' : 'Dollar value';
        $leftOut = count($file->rows) - $counts[ActivityFile::IMPORT];
        $unknownSymbols = [];
        foreach ($file->rows as $r) {
            if ($r['state'] === ActivityFile::UNKNOWN_SYMBOL) {
                $unknownSymbols[$r['reason']][] = $r['line'];
            }
        }
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $pending->fileName }}, {{ Show::count(count($file->rows), 'row') }}@if ($range !== null), {{ Show::shortDay($range[0]) }} to {{ Show::shortDay($range[1]) }}@endif, into {{ $account->name }}{{ $remembered ? ', with the columns and actions remembered for it' : '' }}</p>

        <ul class="count-list" aria-label="This file">
            <li><strong>{{ $counts[ActivityFile::IMPORT] }}</strong> to import</li>
            @if ($counts[ActivityFile::DUPLICATE] > 0)
                <li><strong>{{ $counts[ActivityFile::DUPLICATE] }}</strong> {{ $counts[ActivityFile::DUPLICATE] === 1 ? 'duplicate' : 'duplicates' }}, left out</li>
            @endif
            @if ($counts[ActivityFile::ALREADY] > 0)
                <li><strong>{{ $counts[ActivityFile::ALREADY] }}</strong> already in Keep, left out</li>
            @endif
            @if ($counts[ActivityFile::UNKNOWN_ACTION] > 0)
                <li><strong>{{ $counts[ActivityFile::UNKNOWN_ACTION] }}</strong> unknown {{ $counts[ActivityFile::UNKNOWN_ACTION] === 1 ? 'action' : 'actions' }}, not imported</li>
            @endif
            @if ($counts[ActivityFile::SKIPPED] > 0)
                <li><strong>{{ $counts[ActivityFile::SKIPPED] }}</strong> set to "Not imported"</li>
            @endif
            @if ($counts[ActivityFile::UNKNOWN_SYMBOL] > 0)
                <li><strong>{{ $counts[ActivityFile::UNKNOWN_SYMBOL] }}</strong> with a symbol Keep doesn't know</li>
            @endif
            @if ($counts[ActivityFile::UNREADABLE] > 0)
                <li><strong>{{ $counts[ActivityFile::UNREADABLE] }}</strong> can't be read</li>
            @endif
            @if ($counts[ActivityFile::REFUSED] > 0)
                <li><strong>{{ $counts[ActivityFile::REFUSED] }}</strong> refused until you type a value</li>
            @endif
            @if ($counts['flipped'] > 0)
                <li><strong>{{ $counts['flipped'] }}</strong> with its sign flipped, read by its action</li>
            @endif
        </ul>

        @if ($refusal !== null)
            <div class="notice warning" role="status"><strong>This file can't be imported as it is.</strong> {{ $refusal['message'] }}</div>
        @endif

        @foreach ($unknownSymbols as $reason => $lines)
            <div class="notice info" role="status"><strong>{{ $reason }}.</strong> {{ count($lines) === 1 ? 'Line '.$lines[0].' is' : 'Lines '.Show::list(array_map('strval', $lines)).' are' }} not imported. Symbols are yours: <a href="{{ route('plan.investments.securities.create') }}">add it</a> first if you hold it, then read the rows again.</div>
        @endforeach

        <form method="post" action="{{ route('plan.investments.activity.import.commit', $pending->token) }}" class="stack" novalidate>
            @csrf
            <section class="panel" aria-labelledby="ir-title">
                <div class="panel-heading"><div>
                    <p class="eyebrow">Nothing is saved until you import</p>
                    <h2 id="ir-title">Review the rows</h2>
                    <p class="muted small">Into {{ $account->name }}. {{ $hasId ? 'Duplicates are found by the file\'s own ID column.' : 'A duplicate is the same date, kind, symbol, quantity and amount as another row (this file has no ID column).' }}@if ($other !== null) Transfers are with {{ $other->name }}: each one's other half is added there.@endif</p>
                </div></div>
                <div class="table-wrap" role="region" aria-labelledby="ir-cap" tabindex="0">
                    <table class="imp-table two-line">
                        <caption id="ir-cap" class="visually-hidden">Every row of the file: how Keep reads it, or why it is left out</caption>
                        <thead><tr><th scope="col">Line</th>@if ($hasId)<th scope="col">ID</th>@endif<th scope="col">Date</th><th scope="col">{{ $mapping->column('action') }}</th><th scope="col">Symbol</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">{{ $moneyLabel }}</th><th scope="col">What happens</th></tr></thead>
                        <tbody>
                            @foreach ($file->rows as $row)
                                @php
                                    $in = $row['state'] === ActivityFile::IMPORT;
                                    $refusedHere = $refusal !== null && $refusal['line'] === $row['line'];
                                    $typedError = $file->errors[$row['line']] ?? $errors->first('values.'.$row['line']) ?: null;
                                @endphp
                                <tr @class(['is-left-out' => ! $in, 'is-flagged' => $refusedHere])>
                                    <th scope="row">Line {{ $row['line'] }}</th>
                                    @if ($hasId)<td data-label="ID">{{ $row['id'] === '' ? '—' : $row['id'] }}</td>@endif
                                    <td data-label="Date">@if ($row['date'] !== null)<time datetime="{{ $row['date'] }}">{{ Show::shortDay($row['date']) }}</time>@else{{ $row['date_text'] === '' ? '—' : $row['date_text'] }}@endif</td>
                                    <td data-label="Action">{{ $row['action'] === '' ? '—' : $row['action'] }}</td>
                                    <td data-label="Symbol">@if ($row['symbol'] === '')<span class="muted">—</span>@else<span class="sym">{{ $row['symbol'] }}</span>@endif</td>
                                    <td class="numeric" data-label="Quantity">@if ($row['quantity_text'] === '')<span class="muted">—</span>@else<span class="qty">{{ str_replace('-', '−', $row['quantity_text']) }}</span>@endif</td>
                                    <td class="numeric lead-cell main-amount" data-label="{{ $moneyLabel }}">@if ($row['money'] !== null)<span class="amount">{{ $mapping->column('amount') !== null ? $row['money']->formatSigned() : $row['money']->format() }}</span>@elseif ($row['money_text'] === '')<span class="muted">None</span>@else{{ $row['money_text'] }}@endif</td>
                                    <td class="wide-cell" data-label="">
                                        <span class="row-state">{{ $in ? ActivityKind::from($row['kind'])->label() : $row['reason'] }}</span>
                                        @foreach ($row['notes'] as $note)
                                            <span class="label-note">@if ($row['flipped'] && str_starts_with($note, 'Its quantity'))<span class="flag-mark chip warn">{{ $note }}</span>@else{{ $note }}@endif</span>
                                        @endforeach
                                        @if ($refusedHere)
                                            <span class="label-note"><span class="flag-mark chip warn">The import stops here: see the reason above.</span></span>
                                        @endif
                                        @if ($row['can_keep'] || $row['kept'])
                                            <label class="choice" for="keep-{{ $row['line'] }}"><input id="keep-{{ $row['line'] }}" name="keep[{{ $row['line'] }}]" type="checkbox" value="1" @checked($row['kept'])><span>Import it anyway</span></label>
                                        @endif
                                        @if (in_array($row['state'], [ActivityFile::UNKNOWN_ACTION, ActivityFile::SKIPPED], true))
                                            <a href="{{ route('plan.investments.activity.import.map', $pending->token) }}">Map it</a>
                                        @endif
                                        @if ($row['state'] === ActivityFile::UNKNOWN_SYMBOL)
                                            <a href="{{ route('plan.investments.securities.create') }}">Add it</a>
                                        @endif
                                        @if ($row['state'] === ActivityFile::REFUSED || $row['typed'] !== '')
                                            <div class="field">
                                                <label for="value-{{ $row['line'] }}">{{ $row['needs'] ?? 'The value you typed' }}</label>
                                                <input id="value-{{ $row['line'] }}" name="values[{{ $row['line'] }}]" type="text" inputmode="decimal" value="{{ $row['typed'] }}" @if ($typedError !== null) aria-invalid="true" aria-describedby="value-{{ $row['line'] }}-error" @endif>
                                                @if ($typedError !== null)
                                                    <p class="error" id="value-{{ $row['line'] }}-error">{{ $typedError }}</p>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
            <div class="form-actions">
                @if ($counts[ActivityFile::IMPORT] > 0 && $refusal === null)
                    <button type="submit" class="button primary">Import {{ Show::count($counts[ActivityFile::IMPORT], 'row') }}</button>
                @endif
                <button type="submit" class="button secondary" formaction="{{ route('plan.investments.activity.import.review.store', $pending->token) }}">Read the rows again</button>
                <a class="button secondary" href="{{ route('plan.investments.activity.import.map', $pending->token) }}">Change the columns or actions</a>
            </div>
            @if ($counts[ActivityFile::IMPORT] === 0)
                <p class="muted">Nothing in this file is added to Keep{{ $leftOut > 0 ? ': every row is left out, as listed' : '' }}.</p>
            @endif
            <p class="muted small">Ticked a duplicate or typed a value? Read the rows again to see them before importing. Each imported activity can be changed or removed from Activity afterwards, and a sale's lots chosen there. The import can be undone as a whole from Activity › <a href="{{ route('plan.investments.activity.imports', ['account' => $account->id]) }}">Past imports</a>.</p>
        </form>

        <form method="post" action="{{ route('plan.investments.activity.import.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
    @include('partials.advice-foot')
@endsection

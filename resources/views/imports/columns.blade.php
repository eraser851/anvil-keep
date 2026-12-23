@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Imports\Csv\CsvColumns')
@use('App\Imports\ImportPreview')

@section('title', 'Match the columns')
@section('heading', 'Match the columns')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), 'Import a statement' => null]" />
@endsection

@section('content')
    @include('imports.steps', ['at' => 2])

    @php
        $style = old('amounts', $columns?->amountStyle ?? CsvColumns::TWO);
        $two = $style === CsvColumns::TWO;
        $pick = static fn (string $field, ?string $value) => (string) old($field, $value ?? '');
        $used = static function (string $name) use ($columns): ?string {
            if ($columns === null) {
                return null;
            }

            return match ($name) {
                $columns->date => 'Date',
                $columns->payee => 'Payee',
                $columns->memo => 'Memo',
                $columns->amount => 'Amount',
                $columns->out => 'Money out',
                $columns->in => 'Money in',
                default => null,
            };
        };
        $unused = $columns === null ? [] : $columns->unused();
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="file-line"><strong>{{ $pending->fileName }}</strong> <span class="muted">· CSV{{ $account !== null ? ' · into '.$account->name : '' }} · {{ Show::count($lines, 'line') }}{{ $hasHeader ? ': the column names and '.Show::count(max(0, $lines - 1), 'row') : '' }}</span></p>

        @if ($preview->columnsStatus === ImportPreview::COLUMNS_CHANGED && $preview->columnsNote !== null)
            <div class="notice info" role="status"><strong>The columns have changed</strong>{{ $preview->columnsNote }}</div>
        @elseif ($preview->columnsStatus === ImportPreview::COLUMNS_NEW)
            <div class="notice info" role="status"><strong>The first file for {{ $account?->name ?? 'this account' }}</strong>Keep has guessed which column is which from the column names and the rows: check each one against the preview below. Keep remembers them for next time.</div>
        @endif

        @foreach ($preview->notes as $note)
            <p class="muted small">{{ $note }}</p>
        @endforeach

        <form class="stack-lg" method="post" action="{{ route('imports.pending.columns.store', $pending->token) }}" novalidate>
            @csrf
            <section class="panel" aria-labelledby="cols-title">
                <div class="panel-heading"><div><p class="eyebrow">Columns</p><h2 id="cols-title">What each column holds</h2></div></div>
                <div class="stack-lg">
                    <fieldset class="stack-sm">
                        <legend>How the file shows amounts</legend>
                        <div class="choice-stack">
                            <label class="choice"><input type="radio" name="amounts" value="{{ CsvColumns::TWO }}" @checked($style === CsvColumns::TWO)><span>Two columns: money out, and money in</span></label>
                            <label class="choice"><input type="radio" name="amounts" value="{{ CsvColumns::MINUS_OUT }}" @checked($style === CsvColumns::MINUS_OUT)><span>One column, where a minus sign means money out</span></label>
                            <label class="choice"><input type="radio" name="amounts" value="{{ CsvColumns::MINUS_IN }}" @checked($style === CsvColumns::MINUS_IN)><span>One column, where a minus sign means money in<span class="help">Some card statements show purchases as plus amounts.</span></span></label>
                        </div>
                        @if ($preview->amountReason !== null)
                            <p class="help">{{ $preview->amountReason }}</p>
                        @endif
                    </fieldset>

                    <div class="form-grid">
                        @if ($two)
                            @include('imports.column-select', ['id' => 'map-out', 'name' => 'out', 'label' => 'Money out column', 'names' => $names, 'value' => $pick('out', $columns?->out)])
                            @include('imports.column-select', ['id' => 'map-in', 'name' => 'in', 'label' => 'Money in column', 'names' => $names, 'value' => $pick('in', $columns?->in)])
                        @else
                            @include('imports.column-select', ['id' => 'map-amount', 'name' => 'amount', 'label' => 'Amount column', 'names' => $names, 'value' => $pick('amount', $columns?->amount)])
                        @endif
                        @include('imports.column-select', ['id' => 'map-date', 'name' => 'date', 'label' => 'Date column', 'names' => $names, 'value' => $pick('date', $columns?->date)])
                        <div class="field">
                            <label for="map-format">Date format</label>
                            <select id="map-format" name="format" @if ($preview->dateReason !== null) aria-describedby="map-format-help" @endif>
                                @foreach ($formats as $format)
                                    <option value="{{ $format->value }}" @selected($pick('format', $columns?->dateFormat->value) === $format->value)>{{ $format->label() }}</option>
                                @endforeach
                            </select>
                            @if ($preview->dateReason !== null)
                                <p class="help" id="map-format-help">{{ $preview->dateReason }}</p>
                            @endif
                        </div>
                        @include('imports.column-select', ['id' => 'map-payee', 'name' => 'payee', 'label' => 'Payee column', 'names' => $names, 'value' => $pick('payee', $columns?->payee)])
                        @include('imports.column-select', ['id' => 'map-memo', 'name' => 'memo', 'label' => 'Memo column', 'names' => $names, 'value' => $pick('memo', $columns?->memo), 'optional' => true])
                    </div>

                    <p class="muted small">{{ $hasHeader ? 'The first line of the file holds the column names.' : 'This file has no line of column names, so its columns are called Column 1, Column 2 and so on.' }}@if ($unused !== []) Not used: {{ implode(', ', array_slice($unused, 0, -1)) }}{{ count($unused) > 1 ? ' and ' : '' }}{{ end($unused) }}.@endif</p>
                    <div class="form-actions"><button type="submit" class="button secondary" name="then" value="preview">Update the preview</button></div>
                </div>
            </section>

            <section class="panel" aria-labelledby="raw-title">
                <div class="panel-heading"><div><p class="eyebrow">Preview</p><h2 id="raw-title">The first rows of your file</h2></div></div>
                <div class="scroll-box" role="region" aria-labelledby="raw-title" tabindex="0">
                    <table>
                        <caption class="visually-hidden">The first rows of {{ $pending->fileName }} as they are in the file, with what Keep reads from each column</caption>
                        <thead>
                            <tr>
                                @foreach ($names as $name)
                                    <th scope="col">{{ $name }}</th>
                                @endforeach
                            </tr>
                            <tr class="map-row">
                                @foreach ($names as $name)
                                    @php $role = $used($name); @endphp
                                    <th scope="col"><span class="visually-hidden">Read as: </span><span @class(['status', 'neutral' => $role === null])>{{ $role ?? 'Not used' }}</span></th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rawRows as $cells)
                                <tr>
                                    @foreach ($names as $index => $name)
                                        <td>{{ $cells[$index] ?? '' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted small">Scroll the table sideways to see every column.</p>
            </section>

            @if ($readRows !== [])
                <section class="panel" aria-labelledby="read-title">
                    <div class="panel-heading"><div><p class="eyebrow">Preview</p><h2 id="read-title">How Keep reads them</h2></div></div>
                    <div class="table-wrap">
                        <table class="stack-table">
                            <caption class="visually-hidden">The same rows, as Keep will import them</caption>
                            <thead><tr><th scope="col">Date</th><th scope="col">Payee</th><th scope="col">Memo</th><th scope="col" class="numeric">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($readRows as $row)
                                    <tr>
                                        @if ($row->row->isReadable())
                                            <td><time datetime="{{ $row->row->date }}">{{ Show::day($row->row->date) }}</time></td>
                                            <td data-label="Payee"><span class="payee">{{ $row->row->bankText }}</span></td>
                                            <td data-label="Memo">@if ($row->row->memo === null)<span class="muted">None</span>@else{{ $row->row->memo }}@endif</td>
                                            <td class="numeric" data-label="Amount"><span class="amount">{{ $row->row->amount->formatSigned() }}</span></td>
                                        @else
                                            <td colspan="4" data-label="Row {{ $row->line() }}"><span class="status warning chip warn">Can't be read</span> {{ $row->reason ?? $row->row->problem }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            <section class="panel stack" aria-label="Remember">
                <label class="choice"><input type="checkbox" name="remember" value="1" @checked((bool) old('remember', $pending->choices['remember_columns'] ?? true))><span>Remember these columns for {{ $account?->name ?? 'this account' }}<span class="help">Next time, a file with the same columns goes straight to the review.</span></span></label>
                <div class="form-actions">
                    <button type="submit" class="button primary" name="then" value="review">Continue to review</button>
                    <a class="button secondary" href="{{ route('imports.create') }}">Back</a>
                </div>
            </section>
        </form>

        <form method="post" action="{{ route('imports.pending.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
@endsection

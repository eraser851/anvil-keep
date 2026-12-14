@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Importing prices, step 2 (Keep 0.5, plan section F and step 9): which column holds what,
    guessed from the column names (or the cells), beside the file's first rows as they are.
    A price file: the date and its format, the symbol, the price. A positions file: the
    symbol, the quantity, and the price, the value or both. Remembered for the next file.
      pending  the waiting file; kind  "prices" or "positions"; account, date  a positions file's
      columns  PriceFileColumns (the guess or the choice), or null; reason, dateReason  why
      names, hasHeader, rawRows, rowCount  the file; formats  DateFormat::cases(); remember
      problem  why nothing could be guessed, or null
--}}

@section('title', 'Match the columns')
@section('heading', 'Match the columns')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Prices' => route('plan.investments.prices'), 'Import' => null]" />
@endsection

@section('content')
    @include('investments.tabs')

    @php
        $positions = $kind === 'positions';
        $pick = static fn (string $field, ?string $value): string => (string) old($field, $value ?? '');
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="file-line"><strong>{{ $pending->fileName }}</strong> <span class="muted">· {{ $positions ? 'Positions' : 'Prices' }}{{ $positions && $account !== null ? ' in '.$account->name.' on '.Show::shortDay($date) : '' }} · {{ Show::count($rowCount, 'row') }}</span></p>

        @if ($problem !== null)
            <div class="notice warning" role="status"><strong>Keep could not guess the columns</strong>{{ $problem }}</div>
        @elseif ($reason !== null)
            <div class="notice info" role="status"><strong>Check the columns</strong>{{ $reason }} Keep remembers them for the next file with the same columns.</div>
        @endif

        <form class="stack-lg" method="post" action="{{ route('plan.investments.prices.import.columns.store', $pending->token) }}" novalidate>
            @csrf
            <section class="panel" aria-labelledby="pc-title">
                <div class="panel-heading"><div><p class="eyebrow">Columns</p><h2 id="pc-title">What each column holds</h2></div></div>
                <div class="stack-lg">
                    <div class="form-grid">
                        @include('imports.column-select', ['id' => 'map-symbol', 'name' => 'symbol', 'label' => 'Symbol column', 'names' => $names, 'value' => $pick('symbol', $columns?->symbol)])
                        @if ($positions)
                            @include('imports.column-select', ['id' => 'map-quantity', 'name' => 'quantity', 'label' => 'Quantity column', 'names' => $names, 'value' => $pick('quantity', $columns?->quantity)])
                            @include('imports.column-select', ['id' => 'map-price', 'name' => 'price', 'label' => 'Price column', 'names' => $names, 'value' => $pick('price', $columns?->price), 'optional' => true])
                            @include('imports.column-select', ['id' => 'map-value', 'name' => 'value', 'label' => 'Value column', 'names' => $names, 'value' => $pick('value', $columns?->value), 'optional' => true])
                        @else
                            @include('imports.column-select', ['id' => 'map-date', 'name' => 'date', 'label' => 'Date column', 'names' => $names, 'value' => $pick('date', $columns?->date)])
                            <div class="field">
                                <label for="map-format">Date format</label>
                                <select id="map-format" name="format" @if ($dateReason !== null) aria-describedby="map-format-help" @endif>
                                    @foreach ($formats as $format)
                                        <option value="{{ $format->value }}" @selected($pick('format', $columns?->dateFormat->value) === $format->value)>{{ $format->label() }}</option>
                                    @endforeach
                                </select>
                                @if ($dateReason !== null)
                                    <p class="help" id="map-format-help">{{ $dateReason }}</p>
                                @endif
                            </div>
                            @include('imports.column-select', ['id' => 'map-price', 'name' => 'price', 'label' => 'Price column', 'names' => $names, 'value' => $pick('price', $columns?->price)])
                        @endif
                        <div class="field">
                            <label for="map-decimal">Decimal mark</label>
                            <select id="map-decimal" name="decimal" aria-describedby="map-decimal-help">
                                <option value="." @selected($pick('decimal', $columns?->decimalMark) !== ',')>A point, like 1,234.56</option>
                                <option value="," @selected($pick('decimal', $columns?->decimalMark) === ',')>A comma, like 1.234,56</option>
                            </select>
                            <p class="help" id="map-decimal-help">How the file writes the numbers' decimals.</p>
                        </div>
                    </div>
                    @if ($positions)
                        <p class="muted small">A row with a price sets it; a row with only a value sets the value divided by the quantity, to 12 decimal places. The file's day is the one chosen with it.</p>
                    @endif
                    <p class="muted small">{{ $hasHeader ? 'The first line of the file holds the column names.' : 'This file has no line of column names, so its columns are called Column 1, Column 2 and so on.' }}</p>
                </div>
            </section>

            <section class="panel" aria-labelledby="praw-title">
                <div class="panel-heading"><div><p class="eyebrow">The file</p><h2 id="praw-title">The first rows of your file</h2></div></div>
                <div class="scroll-box" role="region" aria-labelledby="praw-title" tabindex="0">
                    <table class="file-rows">
                        <caption class="visually-hidden">The first rows of {{ $pending->fileName }} as they are in the file, with what Keep reads from each column</caption>
                        <thead>
                            <tr>
                                @foreach ($names as $name)
                                    <th scope="col">{{ $name }}</th>
                                @endforeach
                            </tr>
                            <tr class="map-row">
                                @foreach ($names as $name)
                                    @php $role = $columns?->roleOf($name); @endphp
                                    <th scope="col"><span class="visually-hidden">Read as: </span><span @class(['status', 'neutral' => $role === null])>{{ $role ?? 'Not used' }}</span></th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rawRows as $cells)
                                <tr>
                                    @foreach ($names as $index => $name)
                                        <td data-label="{{ $name }}{{ $columns?->roleOf($name) !== null ? ' (read as '.mb_strtolower($columns->roleOf($name)).')' : '' }}">{{ $cells[$index] ?? '' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel stack" aria-label="Remember">
                <label class="choice"><input type="checkbox" name="remember" value="1" @checked((bool) old('remember', $remember))><span>Remember these columns {{ $positions ? 'for '.($account?->name ?? 'this account') : 'for price files' }}<span class="help">Next time, a file with the same columns goes straight to the preview.</span></span></label>
                <div class="form-actions">
                    <button type="submit" class="button primary">Continue to the preview</button>
                    <a class="button secondary" href="{{ route('plan.investments.prices.import', ['kind' => $kind]) }}">Back</a>
                </div>
            </section>
        </form>

        <form method="post" action="{{ route('plan.investments.prices.import.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
    @include('partials.advice-foot')
@endsection

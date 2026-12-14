@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Invest\ActivityFiles\ActivityMapping')
@use('App\Http\Controllers\ActivityImportController')

{{--
    Importing activity, step 2 (Keep 0.5, plan section G and step 10, mockup YM27): which column
    holds what, which way the file signs a sale's quantity, what each of the file's actions is in
    Keep, the category a stand-alone fee takes and the account transfers go to and come from;
    guessed (or remembered for the account) beside the file's first rows. Remembered for the
    account when the file is imported.
      pending, account  the file and its account; columns  role => column (or null)
      format, dateReason, decimal, sign  as guessed or chosen; reason, matched  how
      inFile  action => rows; actions  action => kind ("" not imported); unknown  actions Keep doesn't know
      names, hasHeader, rawRows, rowCount, formats  the file; categories, feeCategory; others, transferAccount; remember
--}}

@section('title', 'Import activity')
@section('heading', 'Import activity')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), 'Import, step 2 of 3' => null]" />
@endsection

@section('content')
    @include('investments.tabs')

    @php
        $pick = static fn (string $role): string => (string) old('col_'.$role, $columns[$role] ?? '');
        $kinds = ActivityImportController::kindLabels();
        $main = array_diff(array_keys(ActivityMapping::ROLES), ActivityMapping::CRYPTO_ROLES);
        $cryptoUsed = array_filter(array_intersect_key($columns, array_flip(ActivityMapping::CRYPTO_ROLES))) !== [];
        $cryptoOpen = $cryptoUsed || collect(ActivityMapping::CRYPTO_ROLES)->contains(fn ($r) => $errors->has('col_'.$r));
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $pending->fileName }} · {{ Show::count($rowCount, 'row') }} · into {{ $account->name }}</p>

        @if ($reason !== null)
            <div class="notice info" role="status"><strong>Check the columns and the actions</strong>{{ $reason }} Keep remembers them for {{ $account->name }}.</div>
        @endif

        <form class="stack-lg" method="post" action="{{ route('plan.investments.activity.import.map.store', $pending->token) }}" novalidate>
            @csrf
            <section class="panel" aria-labelledby="im-col-title">
                <div class="panel-heading"><div><p class="eyebrow">{{ $matched }}</p><h2 id="im-col-title">Columns</h2><p class="muted small">The date and the action are needed, and the amount (the cash, as a brokerage's file gives it) or the dollar value (before any fee, as an exchange's file gives it).</p></div></div>
                <div class="stack-lg">
                    <div class="form-grid">
                        @foreach ($main as $role)
                            @include('imports.column-select', ['id' => 'map-'.str_replace('_', '-', $role), 'name' => 'col_'.$role, 'label' => ActivityMapping::ROLES[$role], 'names' => $names, 'value' => $pick($role), 'optional' => ! in_array($role, ['date', 'action'], true)])
                        @endforeach
                        <div class="field">
                            <label for="map-format">Date format</label>
                            <select id="map-format" name="format" @if ($dateReason !== null) aria-describedby="map-format-help" @endif>
                                @foreach ($formats as $f)
                                    <option value="{{ $f->value }}" @selected(old('format', $format->value) === $f->value)>{{ $f->label() }}</option>
                                @endforeach
                            </select>
                            @if ($dateReason !== null)
                                <p class="help" id="map-format-help">{{ $dateReason }}</p>
                            @endif
                        </div>
                        <div class="field">
                            <label for="map-decimal">Decimal mark</label>
                            <select id="map-decimal" name="decimal" aria-describedby="map-decimal-help">
                                <option value="." @selected(old('decimal', $decimal) !== ',')>A point, like 1,234.56</option>
                                <option value="," @selected(old('decimal', $decimal) === ',')>A comma, like 1.234,56</option>
                            </select>
                            <p class="help" id="map-decimal-help">How the file writes the numbers' decimals.</p>
                        </div>
                    </div>
                    <details class="stack" @if ($cryptoOpen) open @endif>
                        <summary>Columns for coins: the file's own ID, a fee paid in a coin, the coin got in a trade</summary>
                        <div class="form-grid">
                            @foreach (ActivityMapping::CRYPTO_ROLES as $role)
                                @include('imports.column-select', ['id' => 'map-'.str_replace('_', '-', $role), 'name' => 'col_'.$role, 'label' => ActivityMapping::ROLES[$role], 'names' => $names, 'value' => $pick($role), 'optional' => true])
                            @endforeach
                        </div>
                        <p class="muted small">With an ID column, a row is a duplicate when its ID is one Keep has seen. A transfer's network fee paid in the coin sent is a small sale at the fee's dollar value, so it needs that value.</p>
                    </details>
                </div>
            </section>

            <section class="panel" aria-labelledby="im-sign-title">
                <div class="panel-heading"><div><p class="eyebrow">Plus and minus</p><h2 id="im-sign-title">Signs</h2></div></div>
                <fieldset class="choice-list" @error('sign') aria-describedby="im-sign-error" @enderror>
                    <legend>In this file, a sale's quantity is</legend>
                    <label class="choice"><input type="radio" name="sign" value="minus" @checked(old('sign', $sign) === 'minus')><span>Minus (−5 for 5 sold)</span></label>
                    <label class="choice"><input type="radio" name="sign" value="plus" @checked(old('sign', $sign) === 'plus')><span>Plus (5 for 5 sold)</span></label>
                </fieldset>
                @error('sign')
                    <p class="error" id="im-sign-error">{{ $message }}</p>
                @enderror
                <p class="muted small">Either way, the action decides: a "Sell" row with the other sign is read as a sale and shown on the next page.</p>
            </section>

            <section class="panel" aria-labelledby="im-act-title">
                <div class="panel-heading"><div><p class="eyebrow">Once for this account</p><h2 id="im-act-title">What each action is</h2><p class="muted small">Opening positions, splits and symbol changes are typed by hand: the file has no column for them. Rules don't apply to trade rows.</p></div></div>
                @error('actions')
                    <p class="error" id="im-actions-error">{{ $message }}</p>
                @enderror
                @if ($inFile === [])
                    <p class="muted">The action column has no actions in it. Choose the column that says what each row is ("Buy", "Sell", "Dividend"...).</p>
                @else
                    <div class="table-wrap">
                        <table class="map-table stack-table">
                            <caption class="visually-hidden">Each action in the file and the kind of activity it becomes</caption>
                            <thead><tr><th scope="col">In the file</th><th scope="col">Rows</th><th scope="col">In Keep</th></tr></thead>
                            <tbody>
                                @foreach (array_keys($inFile) as $i => $action)
                                    @php $isUnknown = in_array($action, $unknown, true); @endphp
                                    <tr>
                                        <th scope="row">{{ $action }}</th>
                                        <td data-label="Rows">{{ $inFile[$action] }}</td>
                                        <td>
                                            <label class="visually-hidden" for="am-{{ $i }}">Keep's kind for {{ $action }}</label>
                                            <select id="am-{{ $i }}" name="action[{{ $i }}]" @if ($isUnknown) aria-describedby="am-{{ $i }}-help" @endif>
                                                <option value="" @selected((string) old('action.'.$i, $actions[$action] ?? '') === '')>Not imported</option>
                                                @foreach ($kinds as $value => $label)
                                                    <option value="{{ $value }}" @selected((string) old('action.'.$i, $actions[$action] ?? '') === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            @if ($isUnknown)
                                                <p class="help" id="am-{{ $i }}-help">Unknown: its rows are listed and not imported, unless you choose a kind.</p>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="form-grid">
                    <div class="field">
                        <label for="field-fee-category">Category for a stand-alone fee <span class="muted">(optional)</span></label>
                        <select id="field-fee-category" name="fee_category" @error('fee_category') aria-invalid="true" aria-describedby="field-fee-category-error" @enderror>
                            <option value="">Needs a category</option>
                            @include('partials.category-options', ['categories' => $categories, 'selected' => old('fee_category', $feeCategory), 'current' => null])
                        </select>
                        @error('fee_category')
                            <p class="error" id="field-fee-category-error">{{ $message }}</p>
                        @enderror
                    </div>
                    @include('investments.select', ['name' => 'transfer_account', 'label' => 'Transfers go to and come from', 'options' => $others->mapWithKeys(fn ($a) => [$a->id => $a->name])->all(), 'selected' => old('transfer_account', $transferAccount), 'placeholder' => 'No transfers in this file', 'help' => 'For withdrawals and deposits between your own accounts: each transfer\'s other half is added in this account, with the lots moving with their dates and basis.', 'optional' => true])
                </div>
            </section>

            <section class="panel" aria-labelledby="im-raw-title">
                <div class="panel-heading"><div><p class="eyebrow">The file</p><h2 id="im-raw-title">The first rows of your file</h2></div></div>
                <div class="scroll-box" role="region" aria-labelledby="im-raw-title" tabindex="0">
                    <table class="file-rows">
                        <caption class="visually-hidden">The first rows of {{ $pending->fileName }} as they are in the file</caption>
                        <thead>
                            <tr>
                                @foreach ($names as $name)
                                    <th scope="col">{{ $name }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rawRows as $cells)
                                <tr>
                                    @foreach ($names as $index => $name)
                                        <td data-label="{{ $name }}">{{ $cells[$index] ?? '' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted small">{{ $hasHeader ? 'The first line of the file holds the column names.' : 'This file has no line of column names, so its columns are called Column 1, Column 2 and so on.' }}</p>
            </section>

            <section class="panel stack" aria-label="Remember">
                <label class="choice"><input type="checkbox" name="remember" value="1" @checked((bool) old('remember', $remember))><span>Remember these columns and actions for {{ $account->name }}<span class="help">Next time, a file with the same columns goes straight to the review.</span></span></label>
                <div class="form-actions">
                    <button type="submit" class="button primary">Next: review the rows</button>
                    <a class="button secondary" href="{{ route('plan.investments.activity.import', ['account' => $account->id]) }}">Back</a>
                </div>
            </section>
        </form>

        <form method="post" action="{{ route('plan.investments.activity.import.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
    @include('partials.advice-foot')
@endsection

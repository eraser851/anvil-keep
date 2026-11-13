{{--
    Importing from another app, step 2 (Keep 0.3, W10; mockups import-map and import-qif):
    what the preset reads, the account the file goes into, QIF's date order, and each of
    the file's categories matched to one of Keep's. A category is suggested only by the
    same name (WM19); every other starts at "Choose a category".
--}}
@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

@section('title', 'Match the categories')
@section('heading', 'Match the categories')

@section('eyebrow')
    <x-crumbs :trail="['Spending' => route('spending'), 'Imports' => route('imports.index'), 'From '.$file->version => null]" />
@endsection

@section('content')
    @php
        $read = array_filter($file->rows, fn ($r) => $r->date !== null);
        $dates = array_map(fn ($r) => $r->date, $read);
    @endphp
    @include('imports.steps', ['at' => 2, 'second' => 'Match the categories'])

    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $pending->fileName }} · {{ $file->label }} · {{ Show::count(count($file->rows), $file->source === 'qif' ? 'transaction' : 'row') }}@if ($dates !== []), {{ Show::monthDay(min($dates)) }} to {{ Show::monthDay(max($dates)) }}@endif</p>

        <form class="stack-lg" method="post" action="{{ route('imports.pending.categories.store', $pending->token) }}" novalidate>
            @csrf
            <div class="grid-2">
                <section class="panel" aria-labelledby="cols-title">
                    <div class="panel-heading"><div><p class="eyebrow">{{ $file->source === 'qif' ? 'Read from the file' : 'Set by the preset' }}</p><h2 id="cols-title">{{ $file->source === 'qif' ? 'Fields' : 'Columns' }}</h2></div></div>
                    <dl class="facts">
                        @foreach ($file->columns as $field => $column)
                            <dt>{{ $field }}</dt><dd>{{ $column }}</dd>
                        @endforeach
                    </dl>
                    @if ($file->source === 'qif')
                        <fieldset class="stack-sm">
                            <legend>Dates are written</legend>
                            <p class="help">{{ $file->dateNote }}</p>
                            <label class="choice"><input type="radio" name="day_first" value="0" @checked(! $dayFirst)><span>Month first</span></label>
                            <label class="choice"><input type="radio" name="day_first" value="1" @checked($dayFirst)><span>Day first</span></label>
                            <button type="submit" class="button secondary small" name="then" value="dates">Read the dates again</button>
                        </fieldset>
                    @endif
                </section>

                <section class="panel" aria-labelledby="acct-title">
                    <div class="panel-heading"><div><p class="eyebrow">Into</p><h2 id="acct-title">Account</h2></div></div>
                    <div class="stack">
                        <div class="field">
                            <label for="m-account">Keep account</label>
                            <select id="m-account" name="account" aria-describedby="m-account-help{{ $errors->has('account') ? ' m-account-error' : '' }}" @error('account') aria-invalid="true" @enderror>
                                @if ($accountId === null)
                                    <option value="">Choose an account</option>
                                @endif
                                @include('partials.account-options', ['accounts' => $accounts, 'selected' => old('account', $accountId)])
                            </select>
                            <p class="help" id="m-account-help">
                                @if ($file->accounts === [])
                                    {{ $file->source === 'qif' ? 'A QIF file names no account: choose the one it goes into.' : 'The file names no account: choose the one it goes into.' }}
                                @elseif (count($file->accounts) === 1)
                                    The file names its account “{{ $file->accounts[0] }}”.
                                @else
                                    The file holds {{ count($file->accounts) }} accounts. Choose which of them this import reads below; import the file again for each of the others.
                                @endif
                            </p>
                            @error('account')
                                <p class="error" id="m-account-error">{{ $message }}</p>
                            @enderror
                        </div>
                        @if (count($file->accounts) > 1)
                            <div class="field">
                                <label for="m-file-account">The file's account</label>
                                <select id="m-file-account" name="file_account">
                                    @foreach ($file->accounts as $name)
                                        <option value="{{ $name }}" @selected($name === $fileAccount)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </div>
                </section>
            </div>

            <section class="panel" aria-labelledby="map-title">
                <div class="panel-heading"><div><p class="eyebrow">Your categories</p><h2 id="map-title">Match them to Keep's</h2></div></div>
                @if ($rows === [])
                    <p class="muted">The file names no categories. Its rows come in needing a category, or with what your rules set.</p>
                @else
                    <div class="table-wrap">
                        <table class="map-table stack-table">
                            <caption class="visually-hidden">Each category in the file and the Keep category it becomes</caption>
                            <thead><tr><th scope="col">In the file</th><th scope="col">In Keep</th></tr></thead>
                            <tbody>
                                @foreach ($rows as $i => $row)
                                    <tr>
                                        <th scope="row">{{ $row['source'] }}@if ($row['suggested'] !== null)<span class="memo">Same name in Keep</span>@endif</th>
                                        <td data-label="In Keep">
                                            <label class="visually-hidden" for="map-{{ $i }}">Keep category for {{ $row['source'] }}</label>
                                            <select id="map-{{ $i }}" name="map[{{ $i }}]">
                                                <option value="">Choose a category</option>
                                                @include('partials.category-options', ['categories' => $categories, 'selected' => old('map.'.$i, $row['selected'])])
                                            </select>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="muted small">A category is suggested only when Keep has one of the same name. A row whose category you leave at “Choose a category” comes in needing one.</p>
                @endif
                @foreach ($file->notes as $note)
                    <p class="muted small">{{ $note }}</p>
                @endforeach
            </section>

            <div class="form-actions">
                <button type="submit" class="button primary">Next: review the rows</button>
                <a href="{{ route('imports.create') }}">Back</a>
            </div>
        </form>

        <p class="muted small">These presets were tested with sample files written to each format's published description, not with files exported from those apps. If yours looks different, import it as a bank's CSV file and choose its columns one by one.</p>

        <form method="post" action="{{ route('imports.pending.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
@endsection

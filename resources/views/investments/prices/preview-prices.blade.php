@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Invest\Prices')
@use('App\Invest\PriceFiles\PriceFile')

{{--
    Importing a price file, the preview (Keep 0.5, plan section F and step 9, mockup YM31):
    what the file adds and replaces, every row skipped with its reason (an unknown symbol, an
    unreadable row, a repeat, two prices for one day), the first rows, and how many prices each
    security gets, with the month ends the file gives none. Nothing changes before the button.
      pending, columns, rowCount, remembered  the file; file  App\Invest\PriceFiles\PriceFile
      counts  rows in each state; bySecurity  PriceFile::bySecurity()
--}}

@section('title', 'Import prices')
@section('heading', 'Import prices')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Prices' => route('plan.investments.prices'), 'Import' => null]" />
@endsection

@section('content')
    @include('investments.tabs')

    @php
        $skipped = $counts[PriceFile::UNKNOWN] + $counts[PriceFile::UNREADABLE] + $counts[PriceFile::REPEAT] + $counts[PriceFile::CONFLICT];
        $changing = $counts[PriceFile::ADD] + $counts[PriceFile::REPLACE];
        $what = static fn (array $row): string => match ($row['state']) {
            PriceFile::ADD => 'Added',
            PriceFile::REPLACE => 'Replaces '.$row['old']->format().' ('.mb_strtolower(Prices::sourceLabel($row['old_source'])).')',
            PriceFile::SAME => 'The same as Keep\'s: no change',
            PriceFile::UNKNOWN => 'Unknown symbol: skipped',
            PriceFile::REPEAT => 'A repeat: skipped',
            PriceFile::CONFLICT => 'Two prices for one day: skipped',
            default => 'Can\'t be read: skipped',
        };
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $pending->fileName }} · {{ Show::count($rowCount, 'row') }} · {{ $columns->date }}, {{ $columns->symbol }} and {{ $columns->price }} {{ $remembered ? 'as remembered' : 'as matched' }}</p>
        <ul class="count-list" aria-label="This file">
            <li><strong>{{ $counts[PriceFile::ADD] }}</strong> {{ $counts[PriceFile::ADD] === 1 ? 'price' : 'prices' }} to add</li>
            @if ($counts[PriceFile::REPLACE] > 0)
                <li><strong>{{ $counts[PriceFile::REPLACE] }}</strong> to replace a different price</li>
            @endif
            @if ($counts[PriceFile::SAME] > 0)
                <li><strong>{{ $counts[PriceFile::SAME] }}</strong> already in Keep</li>
            @endif
            @if ($counts[PriceFile::UNKNOWN] > 0)
                <li><strong>{{ $counts[PriceFile::UNKNOWN] }}</strong> unknown {{ $counts[PriceFile::UNKNOWN] === 1 ? 'symbol' : 'symbols' }}, skipped</li>
            @endif
            @if ($counts[PriceFile::UNREADABLE] + $counts[PriceFile::REPEAT] + $counts[PriceFile::CONFLICT] > 0)
                <li><strong>{{ $counts[PriceFile::UNREADABLE] + $counts[PriceFile::REPEAT] + $counts[PriceFile::CONFLICT] }}</strong> {{ $counts[PriceFile::UNREADABLE] + $counts[PriceFile::REPEAT] + $counts[PriceFile::CONFLICT] === 1 ? 'row' : 'rows' }} skipped for another reason</li>
            @endif
        </ul>

        @foreach ($file->unknown() as $symbol => $lines)
            <div class="notice info" role="status"><strong>{{ $symbol }} isn't a security in Keep.</strong> {{ count($lines) === 1 ? 'Line '.$lines[0].'\'s price is skipped.' : 'The prices on lines '.Show::list(array_map('strval', $lines)).' are skipped.' }} Symbols are yours: <a href="{{ route('plan.investments.securities.create') }}">add it</a> first if you hold it.</div>
        @endforeach
        @foreach ($file->onOtherDays() as $symbol => $lines)
            <div class="notice info" role="status"><strong>{{ $symbol }} is a symbol in Keep, but not on {{ count($lines) === 1 ? 'the day of line '.$lines[0] : 'the days of lines '.Show::list(array_map('strval', $lines)) }}.</strong> A symbol is matched to the security that had it on the row's day, and a symbol change moves it from one day on. {{ count($lines) === 1 ? 'That price is' : 'Those prices are' }} skipped.</div>
        @endforeach

        @if ($counts[PriceFile::REPLACE] > 0)
            <div class="notice warning" role="status"><strong>{{ Show::count($counts[PriceFile::REPLACE], 'price') }} in the file {{ $counts[PriceFile::REPLACE] === 1 ? 'differs' : 'differ' }} from Keep's for {{ $counts[PriceFile::REPLACE] === 1 ? 'its day' : 'their days' }}.</strong> A day keeps one price per security, so the file's replaces Keep's. Each one is listed below with the price it replaces.</div>
        @endif

        <section class="panel" aria-labelledby="ip-title">
            <div class="panel-heading"><div><p class="eyebrow">The first rows, and every one not simply added</p><h2 id="ip-title">Preview</h2></div></div>
            <div class="table-wrap" role="region" aria-labelledby="ip-cap" tabindex="0">
                <table class="price-table imp-table two-line">
                    <caption id="ip-cap" class="visually-hidden">The price file's first rows, and every row that is replaced, skipped or can't be read</caption>
                    <thead><tr><th scope="col">Line</th><th scope="col">Date</th><th scope="col">Symbol</th><th scope="col" class="numeric">Price</th><th scope="col">What happens</th></tr></thead>
                    <tbody>
                        @foreach ($file->shown() as $row)
                            @php $flagged = ! in_array($row['state'], [PriceFile::ADD, PriceFile::SAME], true); @endphp
                            <tr @class(['is-flagged' => $flagged])>
                                <th scope="row">{{ $row['line'] }}</th>
                                <td data-label="Date">@if ($row['date'] !== null)<time datetime="{{ $row['date'] }}">{{ Show::shortDay($row['date']) }}</time>@else{{ $row['date_text'] === '' ? '—' : $row['date_text'] }}@endif</td>
                                <td data-label="Symbol"><span class="sym">{{ $row['symbol'] === '' ? '—' : $row['symbol'] }}</span></td>
                                <td class="numeric lead-cell" data-label="Price">@if ($row['price'] !== null)<span class="price">{{ $row['price']->format() }}</span>@else{{ $row['price_text'] === '' ? '—' : $row['price_text'] }}@endif</td>
                                <td class="reason" data-label="">
                                    @if ($flagged)<span class="flag-mark chip warn">{{ $what($row) }}</span>@else{{ $what($row) }}@endif
                                    @if ($row['reason'] !== null)<span class="label-note">{{ $row['reason'] }}</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" aria-labelledby="ipc-title">
            <div class="panel-heading"><div><p class="eyebrow">By security</p><h2 id="ipc-title">How many prices each gets</h2></div></div>
            <dl class="facts">
                @foreach ($bySecurity as $s)
                    <dt>{{ $s['symbol'] }}</dt>
                    @php
                        $says = match (true) {
                            $s['count'] === 0 && ! $s['priced_before'] => 'None in this file. It stays "at cost (no price)".',
                            $s['count'] === 0 => 'None in this file.',
                            $s['missing_months'] === [] => Show::count($s['count'], 'price'),
                            default => Show::count($s['count'], 'price').': none for '.Show::list(array_map(fn ($m) => App\Support\DateOnly::parse($m.'-01')->format('F Y'), $s['missing_months'])).', so a day valued then uses the latest price before it',
                        };
                    @endphp
                    <dd>{{ $says }}</dd>
                @endforeach
            </dl>
        </section>

        @if ($changing > 0)
            <form method="post" action="{{ route('plan.investments.prices.import.commit', $pending->token) }}" class="form-actions">
                @csrf
                <button type="submit" class="button primary">{{ $counts[PriceFile::REPLACE] === 0 ? 'Add '.Show::count($counts[PriceFile::ADD], 'price') : ($counts[PriceFile::ADD] === 0 ? 'Replace '.Show::count($counts[PriceFile::REPLACE], 'price') : 'Add '.Show::count($counts[PriceFile::ADD], 'price').' and replace '.$counts[PriceFile::REPLACE]) }}</button>
                <a class="button secondary" href="{{ route('plan.investments.prices.import.columns', $pending->token) }}">Change the columns</a>
            </form>
        @else
            <p class="muted">Nothing in this file changes a price in Keep{{ $skipped > 0 ? ': every row is already there or skipped' : ': every price is already there' }}.</p>
        @endif

        <form method="post" action="{{ route('plan.investments.prices.import.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
    @include('partials.advice-foot')
@endsection

@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Invest\PriceFiles\PositionsFile')
@use('App\Invest\PriceFiles\PriceFile')

{{--
    Importing a positions file, the check (Keep 0.5, plan section F and step 9, mockup YM32):
    each position's quantity in the file against what Keep's lots hold in the account at the
    end of the day, every difference said ("Keep has 165.198708 MWIDX, the file 165.512300"),
    a holding the file has no row for, the rows skipped with their reasons, and the price each
    row sets. The file only checks quantities: it never changes an activity or a lot.
      pending, columns, rowCount, remembered  the file; file  PositionsFile; account  the account
--}}

@section('title', 'Import positions')
@section('heading', 'Import positions')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Prices' => route('plan.investments.prices'), 'Import' => null]" />
@endsection

@section('content')
    @include('investments.tabs')

    @php
        $differences = $file->differences();
        $priced = $file->priced();
        $changing = $file->changing();
        $scales = collect($file->positions)->pluck('scale');
        $sameScale = $scales->unique()->count() === 1 ? $scales->first() : null;
    @endphp

    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">{{ $pending->fileName }} · {{ Show::count($rowCount, 'row') }} · positions in {{ $account->name }} on {{ Show::shortDay($file->date) }}</p>

        @foreach ($differences as $d)
            <div class="notice warning" role="status"><strong>Keep has {{ $d['keep_quantity']->toPlainString() }} {{ $d['symbol'] }}, the file {{ $d['file_quantity'] }}.</strong> The file only checks: Keep never changes a lot to match it. Look for an activity that is missing or typed differently. <a href="{{ route('plan.investments.activity', ['account' => $account->id, 'security' => $d['security_id']]) }}">See {{ $d['symbol'] }}'s activity</a></div>
        @endforeach
        @foreach ($file->missing as $m)
            <div class="notice warning" role="status"><strong>Keep has {{ $m['quantity']->toPlainString() }} {{ $m['symbol'] }}; the file has no row for it.</strong> The file only checks: Keep never changes a lot to match it. If it was sold or moved, look for the activity. <a href="{{ route('plan.investments.activity', ['account' => $account->id, 'security' => $m['security_id']]) }}">See {{ $m['symbol'] }}'s activity</a></div>
        @endforeach
        @if ($differences === [] && $file->missing === [] && $file->positions !== [])
            <div class="notice success" role="status"><strong>Every quantity is the same as Keep's.</strong> Each position in the file matches what Keep's lots hold in {{ $account->name }} at the end of {{ Show::shortDay($file->date) }}.</div>
        @endif

        <section class="panel" aria-labelledby="pp-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">As of {{ Show::shortDay($file->date) }}</p>
                    <h2 id="pp-title">The check</h2>
                    <p class="muted small">A quantity is the same when it is equal at {{ $sameScale !== null ? 'the security\'s '.$sameScale.' decimal places' : 'each security\'s decimal places' }}.</p>
                </div>
            </div>
            @if ($file->positions === [] && $file->missing === [])
                <p class="muted">No row of this file names a security Keep knows.</p>
            @else
                <div class="table-wrap" role="region" aria-labelledby="pp-cap" tabindex="0">
                    <table class="imp-table two-line">
                        <caption id="pp-cap" class="visually-hidden">Each position in the file against Keep's quantity, and the price it sets</caption>
                        <thead><tr><th scope="col">Symbol</th><th scope="col" class="numeric">In the file</th><th scope="col" class="numeric">In Keep</th><th scope="col">Quantity</th><th scope="col" class="numeric">Price it sets</th></tr></thead>
                        <tbody>
                            @foreach ($file->positions as $p)
                                <tr @class(['is-flagged' => $p['check'] === PositionsFile::DIFFERS])>
                                    <th scope="row"><span class="sym">{{ $p['symbol'] }}</span><span class="sec-name">{{ count($p['lines']) === 1 ? 'Line '.$p['lines'][0] : 'Lines '.Show::list(array_map('strval', $p['lines'])) }}</span></th>
                                    <td class="numeric" data-label="In the file"><span class="qty">{{ $p['file_quantity'] }}</span></td>
                                    <td class="numeric" data-label="In Keep">{{ Show::quantity($p['keep_quantity']) }}</td>
                                    <td data-label="Quantity">@if ($p['check'] === PositionsFile::DIFFERS)<span class="flag-mark chip warn">Differs</span>@else Same @endif</td>
                                    <td class="numeric lead-cell" data-label="Price it sets">
                                        @if ($p['price'] === null)
                                            <span class="muted">{{ $p['price_note'] }}</span>
                                        @else
                                            <span class="price">{{ $p['price']->format() }}</span>
                                            @if ($p['price_from'] === 'value')<span class="label-note">The value ÷ the quantity</span>@endif
                                            @if ($p['price_state'] === PriceFile::REPLACE)<span class="label-note">Replaces {{ $p['old']->format() }}</span>@elseif ($p['price_state'] === PriceFile::SAME)<span class="label-note">The same as Keep's</span>@endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            @foreach ($file->missing as $m)
                                <tr class="is-flagged">
                                    <th scope="row"><span class="sym">{{ $m['symbol'] }}</span><span class="sec-name">No row in the file</span></th>
                                    <td class="numeric" data-label="In the file"><span class="muted">—</span></td>
                                    <td class="numeric" data-label="In Keep">{{ Show::quantity($m['quantity']) }}</td>
                                    <td data-label="Quantity"><span class="flag-mark chip warn">Differs</span></td>
                                    <td class="numeric lead-cell" data-label="Price it sets"><span class="muted">None</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @if ($file->skipped !== [])
            <section class="panel" aria-labelledby="ps-title">
                <div class="panel-heading"><div><p class="eyebrow">Skipped</p><h2 id="ps-title">Rows not checked</h2></div></div>
                <div class="table-wrap" role="region" aria-labelledby="ps-cap" tabindex="0">
                    <table class="imp-table two-line">
                        <caption id="ps-cap" class="visually-hidden">The rows of the file that are not checked, with the reason</caption>
                        <thead><tr><th scope="col">Line</th><th scope="col">Symbol</th><th scope="col">Why</th></tr></thead>
                        <tbody>
                            @foreach ($file->skipped as $s)
                                <tr class="is-flagged">
                                    <th scope="row">{{ $s['line'] }}</th>
                                    <td data-label="Symbol"><span class="sym">{{ $s['symbol'] === '' ? '—' : $s['symbol'] }}</span></td>
                                    <td class="reason lead-cell" data-label=""><span class="flag-mark chip warn">{{ $s['state'] === PositionsFile::UNKNOWN ? 'Unknown symbol' : 'Can\'t be read' }}</span><span class="label-note">{{ $s['reason'] }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <p class="muted small">
            @if ($priced === 0)
                No row has a price, so no price is set.
            @elseif ($changing === 0)
                The {{ $priced === 1 ? 'price is' : $priced.' prices are' }} the same as Keep's for that day, so no value changes.
            @else
                {{ Show::count($changing, 'price') }} {{ $changing === 1 ? 'is' : 'are' }} set for {{ Show::shortDay($file->date) }}{{ $priced > $changing ? '; '.($priced - $changing).' already '.($priced - $changing === 1 ? 'is' : 'are').' the same' : '' }}.
            @endif
            @foreach ($file->notes as $note)
                {{ $note }}
            @endforeach
        </p>

        <form method="post" action="{{ route('plan.investments.prices.import.commit', $pending->token) }}" class="form-actions">
            @csrf
            <button type="submit" class="button primary">{{ $priced === 0 ? 'Done' : ($priced === 1 ? 'Set the price' : 'Set the '.$priced.' prices') }}</button>
            <a class="button secondary" href="{{ route('plan.investments.prices.import.columns', $pending->token) }}">Change the columns</a>
        </form>

        <form method="post" action="{{ route('plan.investments.prices.import.cancel', $pending->token) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary small">Cancel this import</button>
        </form>
    </div>
    @include('partials.advice-foot')
@endsection

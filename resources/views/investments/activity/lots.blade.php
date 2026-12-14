@extends('anvil-ui::layouts.app')

@use('App\Invest\HoldingMethods')
@use('App\Support\Show')

{{--
    Choosing a stored sale's lots (Keep 0.5, plan step 8, mockups YM44 and YM45): the lots
    open on the sale's date, a field for each, a running total, and the sale pieces the
    choice makes. Named lots decide a sale whatever the holding's method; "Keep first in,
    first out" takes the names off.
      activity  the sale's row; account, security; symbol  its symbol on its date
      lots      ActivityPreview::lotsBefore()['lots']
      picks     [origin activity id => quantity]: the chosen lots, or what first in, first out takes
      chosen    whether the sale names its lots now
      net       its net proceeds; method  the holding's lot method
      preview   ActivityPreview::run() of the choice, or null
--}}

@section('title', 'Choose lots')
@section('heading', 'Choose lots')

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Activity' => route('plan.investments.activity'), $symbol.' sale' => null]" />
@endsection

@php
    $typed = old('pick');
    $value = fn (int $origin): string => is_array($typed) ? (string) ($typed[$origin] ?? '') : (string) ($picks[$origin] ?? '');
@endphp

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')

        <p class="lead">Sale of {{ $activity->quantity }} {{ $symbol }} on {{ Show::shortDay($activity->date) }} in {{ $account->name }} · net proceeds {{ $net->format() }}</p>

        <form method="post" action="{{ route('plan.investments.activity.lots.store', $activity->id) }}" class="stack" novalidate>
            @csrf
            <div class="visually-hidden" aria-hidden="true"><button type="submit" name="action" value="save" tabindex="-1">Use these lots</button></div>
            <section class="panel" aria-labelledby="cl-title">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">{{ $chosen ? 'Lots chosen' : 'Now '.HoldingMethods::words($method === App\Invest\LotMethod::Chosen ? App\Invest\LotMethod::Fifo : $method) }}</p>
                        <h2 id="cl-title">Choose the lots</h2>
                        <p class="muted small">Name the lots you told your broker at the sale. The change is kept in the sale's history; working the lots out again keeps your choice.</p>
                    </div>
                </div>
                @if ($method === App\Invest\LotMethod::Average)
                    <div class="notice info" role="note"><strong>{{ $security->symbol }} is at average cost in {{ $account->name }}</strong>Its sales take from the pooled lots; there are no lots to name.</div>
                @endif
                <div class="table-wrap" role="region" aria-labelledby="cl-cap" tabindex="0">
                    <table class="lot-table two-line">
                        <caption id="cl-cap" class="visually-hidden">{{ $symbol }}'s open lots on {{ Show::shortDay($activity->date) }}, each with a field for the quantity to sell from it</caption>
                        <thead><tr><th scope="col">Acquired</th><th scope="col" class="numeric">Open</th><th scope="col" class="numeric">Basis</th><th scope="col">Sell from it</th></tr></thead>
                        <tbody>
                            @forelse ($lots as $lot)
                                <tr>
                                    <th scope="row"><time datetime="{{ $lot['acquired'] }}">{{ Show::shortDay($lot['acquired']) }}</time><span class="label-note">{{ $lot['term'] }} term on {{ Show::monthDay($activity->date) }}</span></th>
                                    <td class="numeric" data-label="Open">{{ Show::quantity($lot['quantity']) }}</td>
                                    <td class="numeric" data-label="Basis">@if ($lot['basis'] !== null)<span class="amount">{{ $lot['basis'] }}</span>@else<span class="muted">Unknown</span>@endif</td>
                                    <td class="lot-pick" data-label="Sell from it"><label class="visually-hidden" for="pick-{{ $lot['origin'] }}">Quantity to sell from the lot acquired {{ Show::shortDay($lot['acquired']) }}</label><input id="pick-{{ $lot['origin'] }}" name="pick[{{ $lot['origin'] }}]" type="text" inputmode="decimal" autocomplete="off" value="{{ $value($lot['origin']) }}" data-pick-lot @error('picks') aria-invalid="true" aria-describedby="field-picks-error" @enderror></td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="muted">No open lots on that day.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p id="pick-total" class="running-total" role="status" aria-live="polite" data-pick-total data-pick-of="{{ $activity->quantity }}" data-pick-scale="{{ $security->scale }}">Chosen lots must add up to the sale, {{ $activity->quantity }}.</p>
                @error('picks')
                    <p class="error" id="field-picks-error">{{ $message }}</p>
                @enderror
            </section>

            @if ($preview !== null && $preview['error'] === null && $preview['pieces'] !== [])
                <section class="panel preview-panel" aria-labelledby="prev-title">
                    <div class="panel-heading"><div><p class="eyebrow">Preview</p><h2 id="prev-title">What the sale becomes</h2></div></div>
                    @include('investments.activity.preview', ['preview' => ['cash' => $preview['cash'], 'made' => [], 'pieces' => $preview['pieces'], 'left' => []]])
                </section>
            @endif

            <div class="form-actions">
                <button type="submit" class="button primary" name="action" value="save">Use these lots</button>
                <button type="submit" class="button secondary" name="action" value="preview">Preview</button>
                @if ($chosen)
                    <button type="submit" class="button secondary" name="action" value="fifo">Go back to first in, first out</button>
                @else
                    <a href="{{ route('plan.investments.activity') }}">Keep {{ HoldingMethods::words(App\Invest\LotMethod::Fifo) }}</a>
                @endif
            </div>
        </form>
    </div>
    @include('partials.advice-foot')
@endsection

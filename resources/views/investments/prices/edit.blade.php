@extends('anvil-ui::layouts.app')

@use('App\Support\Show')
@use('App\Invest\Prices')

{{--
    Changing or removing a price (Keep 0.5, plan section F and step 9; no mockup draws this
    page): its day and its price, typed by hand. A day can have one price per security.
      row  the stored price; security  its security; price  App\Money\Price; date  YYYY-MM-DD
--}}

@php $title = 'Price of '.$security->symbol.' on '.Show::shortDay($date); @endphp

@section('title', $title)
@section('heading', $title)

@section('eyebrow')
    <x-crumbs :trail="['Plan' => route('plan'), 'Prices' => route('plan.investments.prices', ['security' => $security->id]), Show::shortDay($date) => null]" />
@endsection

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @include('partials.status')
        <div class="page-grid">
            <section class="panel" aria-label="The price">
                <form class="stack-lg" method="post" action="{{ route('plan.investments.prices.update', $row->id) }}" novalidate>
                    @csrf
                    @method('PUT')
                    <dl class="facts">
                        <dt>Security</dt><dd><span class="sym">{{ $security->symbol }}</span> {{ $security->name }}</dd>
                        <dt>From</dt><dd>{{ Prices::sourceLabel($row->source) }}</dd>
                    </dl>
                    <div class="form-grid">
                        <x-anvil-ui::field name="date" label="Date" type="date" :value="old('date', $date)" />
                        <x-anvil-ui::field name="price" label="Price" :value="old('price', $price->plain())" inputmode="decimal" autocomplete="off" help="Up to 12 decimal places." />
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="button primary">Save changes</button>
                        <a class="button secondary" href="{{ route('plan.investments.prices', ['security' => $security->id]) }}">Cancel</a>
                    </div>
                </form>
            </section>
            <aside class="panel stack" aria-labelledby="pr-remove-title">
                <h2 id="pr-remove-title">Remove this price</h2>
                <p>A day valued after it then uses the price before it, if there is one; with none, {{ $security->symbol }} is valued at what it cost. The change history keeps a record.</p>
                <form method="post" action="{{ route('plan.investments.prices.destroy', $row->id) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button danger">Remove the price</button>
                </form>
            </aside>
        </div>
    </div>
    @include('partials.advice-foot')
@endsection

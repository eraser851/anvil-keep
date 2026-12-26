@extends('anvil-ui::layouts.app')

@use('App\Support\Show')

{{--
    Plan › Investments › Gains › Received coins (Keep 0.5, plan sections E and H, mockups YM38
    and YM40): each time coins were received, with the value entered when they came in (their
    basis). Listed apart: in no income total and no sale.
      rows  Gains::received()
--}}

@section('title', 'Received coins')
@section('eyebrow', 'Plan')
@section('heading', 'Received coins')

@section('content')
    @include('investments.tabs')
    <div class="stack-lg">
        @if ($rows === [])
            <section class="panel" aria-label="Received coins">
            <div class="panel-heading">@include('investments.gains.tabs')</div>
            <x-empty-state illustration="no-results" title="Nothing received" plain>
                Coins from staking, rewards or an airdrop are listed here, each with the value you entered when it came in.
                <x-slot:actions>
                    <x-change-link class="button secondary" href="{{ route('plan.investments.activity.form', 'received') }}">Record coins received</x-change-link>
                </x-slot:actions>
            </x-empty-state>
            </section>
        @else
            <section class="panel" aria-label="Received coins">
                <div class="panel-heading">@include('investments.gains.tabs')</div>
                <div class="table-wrap" role="region" aria-labelledby="rc-cap" tabindex="0">
                    <table class="piece-table two-line qf-18">
                        <caption id="rc-cap" class="visually-hidden">Each time coins were received, with the value entered</caption>
                        <thead><tr><th scope="col">Received</th><th scope="col">Account</th><th scope="col">Coin</th><th scope="col" class="numeric">Quantity</th><th scope="col" class="numeric">Value when received</th><th scope="col">What it was</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $r)
                                <tr>
                                    <th scope="row"><time datetime="{{ $r['date'] }}">{{ Show::shortDay($r['date']) }}</time></th>
                                    <td data-label="Account">{{ $r['account']->name }}</td>
                                    <td data-label="Coin"><span class="sym">{{ $r['symbol'] }}</span></td>
                                    <td class="numeric" data-label="Quantity">{{ Show::quantity($r['quantity']) }}</td>
                                    <td class="numeric lead-cell main-amount" data-label="Value when received"><span class="amount">{{ $r['value']->format() }}</span></td>
                                    <td data-label="What it was">{{ $r['what'] === '' ? '—' : $r['what'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted small">Each is a lot in its account, with the value you entered as its basis and the day received as its date. Keep lists them here and does not add them to its income totals. IRS rulings (Rev. Rul. 2023-14 for staking; Rev. Rul. 2019-24 for airdrops after a hard fork) treat coins like these as income when received, at their value then, and that value becomes their basis.</p>
            </section>
        @endif
    </div>
    @include('partials.advice-foot')
@endsection
